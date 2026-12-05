<?php

namespace App\Services;

use App\Exceptions\IntegrationException;
use App\Models\Website;
use App\Models\WebsiteDomain;

class WebsiteDomainService
{
    public function __construct(
        private CloudflareDnsService $cloudflare,
        private WebsiteDnsLookupService $dnsLookup,
        private WebsiteResolverService $resolver,
        private WebsiteTlsProbeService $tlsProbe,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function information(Website $website): array
    {
        return [
            'domain' => $website->domain,
            'pending_domain' => $website->pending_domain,
            'validated_domain' => $website->validated_domain,
            'domain_validated_at' => $website->domain_validated_at?->toISOString(),
            'method' => $website->domain_connection_method,
            'nameservers' => $website->cloudflare_nameservers ?? [],
            'dns_verification_status' => $website->dns_verification_status,
            'connection_status' => $website->connection_status,
            'ssl_status' => $website->ssl_status,
            'server_ip' => $this->serverIp(),
            'cloudflare_configured' => filled(config('services.cloudflare.api_token')),
        ];
    }

    /**
     * @return array{valid: bool, server_ip: string, message: string}
     */
    public function validateARecords(string $domain): array
    {
        $serverIp = $this->serverIp();
        if ($serverIp === null) {
            throw new IntegrationException(
                'The website server IP is not configured. Set WEBSITE_SERVER_IP or WEBSITE_PUBLIC_HOST.',
                503,
            );
        }

        $rootAddresses = $this->dnsLookup->ipv4($domain);
        $wwwAddresses = $this->dnsLookup->ipv4('www.'.$domain);
        $valid = $rootAddresses === [$serverIp] && $wwwAddresses === [$serverIp];

        return [
            'valid' => $valid,
            'server_ip' => $serverIp,
            'message' => $valid
                ? 'Both A records point to the website server.'
                : 'The root and www A records do not both point to the expected server IP yet. DNS changes can take up to 48 hours to propagate.',
        ];
    }

    /**
     * @return array{valid: bool, server_ip: string, message: string, status: string}
     */
    public function validateDomain(Website $website, string $domain): array
    {
        if ($website->domain || $website->pending_domain || $website->domains()->exists()) {
            throw new IntegrationException('This website already has a domain connection in progress.', 409);
        }

        $result = $this->validateARecords($domain);
        $status = $result['valid'] ? 'validation_successful' : 'validation_required';
        $website->forceFill([
            'validated_domain' => $domain,
            'domain_validated_at' => $result['valid'] ? now() : null,
            'dns_verification_status' => $status,
            'connection_status' => $status,
        ])->save();

        return [...$result, 'status' => $status];
    }

    /**
     * @return array{connection: array<string, mixed>, message: string}
     */
    public function connect(Website $website, string $domain, string $method): array
    {
        if (
            in_array($website->connection_status, ['connected', 'active'], true)
            || $website->domains()->exists()
        ) {
            throw new IntegrationException('A domain is already connected to this website.', 409);
        }

        $validation = $method === 'A_RECORD' ? $this->validateARecords($domain) : null;
        $zone = $method === 'NAMESERVER'
            ? $this->cloudflare->createOrRetrieveZone($domain)
            : null;
        $nameservers = $zone['nameservers'] ?? [];

        if ($method === 'NAMESERVER' && count($nameservers) < 2) {
            throw new IntegrationException('Cloudflare did not return the nameservers for this domain zone.', 502);
        }

        $website->forceFill([
            'pending_domain' => $domain,
            'validated_domain' => null,
            'domain_validated_at' => null,
            'domain_connection_method' => $method,
            'cloudflare_zone_id' => $zone['id'] ?? null,
            'cloudflare_nameservers' => $nameservers,
            'dns_verification_status' => $method === 'A_RECORD'
                ? ($validation['valid'] ? 'validation_successful' : 'validation_required')
                : 'pending',
            'connection_status' => $method === 'A_RECORD' ? 'pending_activation' : 'pending',
            'ssl_status' => $method === 'A_RECORD' ? 'ssl_pending' : 'not_started',
        ])->save();
        $this->syncDomainRecord($website->refresh(), $domain);

        return [
            'connection' => $this->information($website->refresh()),
            'message' => $method === 'NAMESERVER'
                ? 'Update the nameservers at your domain registrar, then verify the delegation here.'
                : ($validation['valid']
                    ? 'Domain added. Activation will be checked automatically.'
                    : 'Domain added. DNS is not pointing to the server yet; it will activate automatically once both A records match.'),
        ];
    }

    /**
     * @return array{connection: array<string, mixed>, message: string}
     */
    public function verify(Website $website): array
    {
        if (! $website->pending_domain || ! $website->domain_connection_method) {
            throw new IntegrationException('Start a domain connection before verifying it.', 422);
        }

        if (in_array($website->connection_status, ['connected', 'active'], true)) {
            return [
                'connection' => $this->information($website),
                'message' => 'This domain is already connected.',
            ];
        }

        $isPendingActivation = $website->connection_status === 'pending_activation';
        $website->forceFill([
            'connection_status' => 'verification_in_progress',
            'dns_verification_status' => 'verification_in_progress',
        ])->save();

        try {
            [$connected, $message, $failed] = $website->domain_connection_method === 'A_RECORD'
                ? $this->verifyARecords($website)
                : $this->verifyNameservers($website);

            if ($connected && $website->domain_connection_method === 'NAMESERVER') {
                $serverIp = $this->serverIp();
                if ($serverIp === null) {
                    throw new IntegrationException('The website server IP is not configured.', 503);
                }

                $this->cloudflare->createMissingWebsiteTrafficRecords($website, $serverIp);
                $message = 'Nameserver delegation verified and website A records are ready in Cloudflare. The domain is connected.';
            }
        } catch (IntegrationException $exception) {
            $website->forceFill([
                'connection_status' => 'failed',
                'dns_verification_status' => 'failed',
            ])->save();
            $this->syncDomainRecord($website->refresh(), $website->pending_domain);

            throw $exception;
        }

        if ($connected) {
            $website->forceFill([
                'domain' => $website->pending_domain,
                'pending_domain' => null,
                'connection_status' => $website->domain_connection_method === 'A_RECORD' ? 'active' : 'connected',
                'dns_verification_status' => 'connected',
                'ssl_status' => 'ssl_pending',
            ])->save();
            $this->resolver->clearCacheForWebsite($website);
        } else {
            $status = $failed
                ? 'failed'
                : ($isPendingActivation
                    ? 'pending_activation'
                    : ($website->domain_connection_method === 'NAMESERVER' ? 'pending' : 'validation_required'));
            $website->forceFill([
                'connection_status' => $status,
                'dns_verification_status' => $failed
                    ? 'failed'
                    : ($website->domain_connection_method === 'NAMESERVER' ? 'pending' : 'validation_required'),
            ])->save();
        }

        $website->refresh();
        $this->syncDomainRecord($website, $website->pending_domain ?? $website->domain);

        return [
            'connection' => $this->information($website),
            'message' => $message,
        ];
    }

    public function checkBackgroundStatus(Website $website): void
    {
        if (
            $website->pending_domain
            && $website->domain_connection_method === 'A_RECORD'
            && $website->connection_status === 'pending_activation'
        ) {
            $pendingDomain = $website->pending_domain;
            if ($this->validateARecords($pendingDomain)['valid']) {
                $updated = Website::query()
                    ->whereKey($website->id)
                    ->where('pending_domain', $pendingDomain)
                    ->where('connection_status', 'pending_activation')
                    ->update([
                        'domain' => $pendingDomain,
                        'pending_domain' => null,
                        'connection_status' => 'active',
                        'dns_verification_status' => 'validation_successful',
                        'ssl_status' => 'ssl_pending',
                    ]);

                if ($updated > 0) {
                    $website->refresh();
                    $this->resolver->clearCacheForWebsite($website);
                    $this->syncDomainRecord($website, $pendingDomain);
                }
            }
        }

        $website->refresh();
        if (
            ! $website->domain
            || ! in_array($website->connection_status, ['active', 'connected'], true)
            || $website->ssl_status === 'ssl_active'
        ) {
            return;
        }

        if ($website->ssl_status !== 'ssl_pending') {
            $website->forceFill(['ssl_status' => 'ssl_pending'])->save();
        }

        $serverIp = $this->serverIp();
        if (
            $serverIp === null
            || $this->dnsLookup->ipv4($website->domain) !== [$serverIp]
            || $this->dnsLookup->ipv4('www.'.$website->domain) !== [$serverIp]
        ) {
            return;
        }

        $rootCertificateIsValid = $this->tlsProbe->hasValidCertificate($website->domain, $serverIp);
        $wwwCertificateIsValid = $this->tlsProbe->hasValidCertificate('www.'.$website->domain, $serverIp);
        if ($rootCertificateIsValid && $wwwCertificateIsValid) {
            $website->forceFill(['ssl_status' => 'ssl_active'])->save();
        }

        $this->syncDomainRecord($website->refresh(), $website->domain);
    }

    private function verifyARecords(Website $website): array
    {
        $validation = $this->validateARecords($website->pending_domain);
        if ($validation['valid']) {
            return [true, 'Both DNS records point to the website server. The domain is connected.', false];
        }

        return [false, $validation['message'], false];
    }

    private function verifyNameservers(Website $website): array
    {
        if (! $website->cloudflare_zone_id) {
            throw new IntegrationException('The Cloudflare zone for this domain is missing. Start the connection again.', 422);
        }

        $expected = array_map(
            static fn (string $nameserver): string => strtolower(rtrim($nameserver, '.')),
            $website->cloudflare_nameservers ?? [],
        );
        $actual = $this->dnsLookup->nameservers($website->pending_domain);
        $delegated = count($expected) >= 2
            && count(array_diff($expected, $actual)) === 0
            && count(array_diff($actual, $expected)) === 0;
        $zone = $this->cloudflare->zoneDetails($website->cloudflare_zone_id);

        if ($delegated && ($zone['status'] ?? null) === 'active') {
            return [true, 'Nameserver delegation and the Cloudflare zone are ready.', false];
        }

        if (in_array($zone['status'] ?? null, ['deleted', 'moved'], true)) {
            return [false, 'The Cloudflare zone is not available. Start the nameserver connection again.', true];
        }

        return [
            false,
            'Nameserver delegation is not active yet. Keep the assigned nameservers at your registrar and allow DNS propagation, then retry.',
            false,
        ];
    }

    private function serverIp(): ?string
    {
        $production = config('app.env') === 'production';
        $configuredIp = config('services.website.server_ip');
        if (
            is_string($configuredIp)
            && filter_var($configuredIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && (! $production || $this->isPublicIpv4($configuredIp))
        ) {
            return $configuredIp;
        }

        if ($production) {
            return null;
        }

        $publicHost = config('services.website.public_host');
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $hostname = is_string($publicHost) && trim($publicHost) !== ''
            ? (parse_url($publicHost, PHP_URL_HOST) ?: $publicHost)
            : $appHost;

        if (! is_string($hostname) || trim($hostname) === '') {
            return null;
        }
        if (filter_var($hostname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ! $production || $this->isPublicIpv4($hostname) ? $hostname : null;
        }

        $resolved = gethostbyname($hostname);

        return $resolved !== $hostname
            && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && (! $production || $this->isPublicIpv4($resolved))
            ? $resolved
            : null;
    }

    private function isPublicIpv4(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    private function syncDomainRecord(Website $website, ?string $domain): void
    {
        if (! $domain) {
            return;
        }

        $record = WebsiteDomain::query()->firstOrNew(['domain' => $domain]);
        if ($record->exists && $record->website_id !== $website->id) {
            throw new IntegrationException('This domain is already assigned to another website.', 409);
        }

        $isConnected = in_array($website->connection_status, ['active', 'connected'], true)
            && $website->domain === $domain;
        $isPrimary = $isConnected
            && ($website->primary_domain === $domain || $website->primary_domain === null);

        $record->forceFill([
            'website_id' => $website->id,
            'method' => $website->domain_connection_method,
            'dns_verification_status' => $website->dns_verification_status,
            'connection_status' => $website->connection_status,
            'ssl_status' => $website->ssl_status,
            'cloudflare_zone_id' => $website->cloudflare_zone_id,
            'cloudflare_nameservers' => $website->cloudflare_nameservers,
            'domain_validated_at' => $website->domain_validated_at,
            'is_primary' => $isPrimary,
        ])->save();

        if ($isPrimary) {
            $website->forceFill(['primary_domain' => $domain])->save();
        }
    }
}
