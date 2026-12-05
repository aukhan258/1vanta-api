<?php

namespace App\Services;

use App\Exceptions\IntegrationException;
use App\Models\Website;
use App\Models\WebsiteDomain;
use Illuminate\Support\Facades\DB;

class WebsiteDomainsService
{
    public function __construct(
        private WebsiteDomainService $legacyDomains,
        private CloudflareDnsService $cloudflare,
        private WebsiteDnsLookupService $dnsLookup,
        private WebsiteTlsProbeService $tlsProbe,
        private WebsiteResolverService $resolver,
    ) {}

    /**
     * @return array{domains: list<array<string, mixed>>, server_ip: string|null}
     */
    public function information(Website $website): array
    {
        return [
            'domains' => $website->domains()
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->get()
                ->map(fn (WebsiteDomain $domain): array => $this->domainInformation($domain))
                ->all(),
            'server_ip' => $this->legacyDomains->information($website)['server_ip'],
        ];
    }

    /**
     * @return array{domain: array<string, mixed>, server_ip: string, message: string}
     */
    public function connect(Website $website, string $domain, string $method = 'A_RECORD'): array
    {
        if ($method === 'NAMESERVER') {
            $serverIp = $this->legacyDomains->information($website)['server_ip'];
            if (! is_string($serverIp) || filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                throw new IntegrationException(
                    'The website server IP is not configured. Set WEBSITE_SERVER_IP or WEBSITE_PUBLIC_HOST.',
                    503,
                );
            }

            $zone = $this->cloudflare->createOrRetrieveZone($domain);
            if (count($zone['nameservers']) < 2) {
                throw new IntegrationException('Cloudflare did not return the nameservers for this domain zone.', 502);
            }

            $domainRecord = $website->domains()->create([
                'domain' => $domain,
                'method' => 'NAMESERVER',
                'dns_verification_status' => 'pending',
                'connection_status' => 'pending',
                'ssl_status' => 'not_started',
                'cloudflare_zone_id' => $zone['id'],
                'cloudflare_nameservers' => $zone['nameservers'],
                'is_primary' => false,
            ]);

            return [
                'domain' => $this->domainInformation($domainRecord),
                'server_ip' => $serverIp,
                'message' => 'Replace the domain nameservers at your registrar with the Cloudflare nameservers shown. Delegation and website DNS will be checked automatically.',
            ];
        }

        if ($method !== 'A_RECORD') {
            throw new IntegrationException('The selected domain connection method is not supported.', 422);
        }

        $validation = $this->legacyDomains->validateARecords($domain);
        $domainRecord = $website->domains()->create([
            'domain' => $domain,
            'method' => 'A_RECORD',
            'dns_verification_status' => $validation['valid'] ? 'validation_successful' : 'validation_required',
            'connection_status' => 'pending_activation',
            'ssl_status' => 'not_started',
            'is_primary' => false,
            'domain_validated_at' => $validation['valid'] ? now() : null,
        ]);

        return [
            'domain' => $this->domainInformation($domainRecord),
            'server_ip' => $validation['server_ip'],
            'message' => $validation['valid']
                ? 'Domain added. Verify it to activate the connection.'
                : 'Domain added. Point the root and www A records to the server IP, then verify the connection.',
        ];
    }

    /**
     * @return array{domain: array<string, mixed>, server_ip: string|null, message: string}
     */
    public function verify(Website $website, WebsiteDomain $domain): array
    {
        if ($domain->website_id !== $website->id) {
            throw new IntegrationException('This domain does not belong to this website.', 404);
        }

        if ($domain->method === 'NAMESERVER') {
            return $this->verifyNameserverDomain($website, $domain);
        }

        if (in_array($domain->connection_status, ['active', 'connected'], true)) {
            $validation = $this->legacyDomains->validateARecords($domain->domain);

            return [
                'domain' => $this->domainInformation($domain),
                'server_ip' => $validation['server_ip'],
                'message' => 'This domain is already connected.',
            ];
        }

        $validation = $this->legacyDomains->validateARecords($domain->domain);
        if (! $validation['valid']) {
            $domain->forceFill([
                'dns_verification_status' => 'validation_required',
                'connection_status' => 'pending_activation',
            ])->save();

            return [
                'domain' => $this->domainInformation($domain->refresh()),
                'server_ip' => $validation['server_ip'],
                'message' => $validation['message'],
            ];
        }

        $this->markConnected($website, $domain);
        $this->resolver->clearCacheForWebsite($website);

        return [
            'domain' => $this->domainInformation($domain->refresh()),
            'server_ip' => $validation['server_ip'],
            'message' => 'Both DNS records point to the website server. The domain is connected.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function makePrimary(Website $website, WebsiteDomain $domain): array
    {
        if ($domain->website_id !== $website->id) {
            throw new IntegrationException('This domain does not belong to this website.', 404);
        }
        if (! in_array($domain->connection_status, ['active', 'connected'], true)) {
            throw new IntegrationException('Only a connected domain can be set as primary.', 422);
        }

        DB::transaction(function () use ($website, $domain): void {
            $website->domains()->update(['is_primary' => false]);
            $domain->forceFill(['is_primary' => true])->save();
            $website->forceFill(['primary_domain' => $domain->domain])->save();
        });

        $this->resolver->clearCacheForWebsite($website);

        return $this->domainInformation($domain->refresh());
    }

    public function delete(Website $website, WebsiteDomain $domain): void
    {
        if ($domain->website_id !== $website->id) {
            throw new IntegrationException('This domain does not belong to this website.', 404);
        }

        $this->resolver->clearCacheForWebsite($website);
        $wasPrimary = $domain->is_primary;

        DB::transaction(function () use ($website, $domain, $wasPrimary): void {
            $domain->delete();

            $primary = $wasPrimary
                ? $website->domains()
                    ->whereIn('connection_status', ['active', 'connected'])
                    ->orderBy('id')
                    ->first()
                : null;

            if ($primary) {
                $primary->forceFill(['is_primary' => true])->save();
            }

            $website->forceFill([
                'primary_domain' => $primary?->domain,
                ...($website->domain === $domain->domain ? [
                    'domain' => null,
                    'domain_connection_method' => null,
                    'cloudflare_zone_id' => null,
                    'cloudflare_nameservers' => null,
                    'connection_status' => 'disconnected',
                    'dns_verification_status' => 'pending',
                    'ssl_status' => 'not_started',
                ] : []),
                ...($website->pending_domain === $domain->domain ? [
                    'pending_domain' => null,
                    'validated_domain' => null,
                    'domain_validated_at' => null,
                    ...($website->domain === null ? [
                        'domain_connection_method' => null,
                        'connection_status' => 'awaiting_dns_configuration',
                        'dns_verification_status' => 'awaiting_dns_configuration',
                        'ssl_status' => 'not_started',
                    ] : []),
                ] : []),
            ])->save();
        });
    }

    public function checkBackgroundStatus(Website $website): void
    {
        foreach ($website->domains()->get() as $domain) {
            if ($domain->method === 'NAMESERVER' && $domain->connection_status === 'pending') {
                $this->verifyNameserverDomain($website, $domain);
                $domain->refresh();
            }

            if ($domain->method === 'A_RECORD' && $domain->connection_status === 'pending_activation') {
                $validation = $this->legacyDomains->validateARecords($domain->domain);
                if ($validation['valid']) {
                    $this->markConnected($website, $domain);
                    $this->resolver->clearCacheForWebsite($website);
                    $domain->refresh();
                } elseif ($domain->dns_verification_status !== 'validation_required') {
                    $domain->forceFill(['dns_verification_status' => 'validation_required'])->save();
                }
            }

            if (
                ! in_array($domain->method, ['A_RECORD', 'NAMESERVER'], true)
                || ! in_array($domain->connection_status, ['active', 'connected'], true)
                || $domain->ssl_status === 'ssl_active'
            ) {
                continue;
            }

            $serverIp = $this->legacyDomains->information($website)['server_ip'];
            if (! is_string($serverIp)) {
                continue;
            }

            if ($domain->method === 'NAMESERVER') {
                $expectedNameservers = array_map(
                    static fn (string $nameserver): string => strtolower(rtrim($nameserver, '.')),
                    $domain->cloudflare_nameservers ?? [],
                );
                $actualNameservers = array_map(
                    static fn (string $nameserver): string => strtolower(rtrim($nameserver, '.')),
                    $this->dnsLookup->nameservers($domain->domain),
                );
                if (
                    count($expectedNameservers) < 2
                    || count(array_diff($expectedNameservers, $actualNameservers)) !== 0
                    || count(array_diff($actualNameservers, $expectedNameservers)) !== 0
                ) {
                    continue;
                }
            }

            if ($domain->method === 'NAMESERVER' && $this->cloudflare->websiteDomainTrafficIsProxied($domain, $serverIp)) {
                $rootCertificateIsValid = $this->hasValidPublicCertificate($domain->domain);
                $wwwCertificateIsValid = $this->hasValidPublicCertificate('www.'.$domain->domain);
            } else {
                $validation = $this->legacyDomains->validateARecords($domain->domain);
                if (! $validation['valid']) {
                    continue;
                }

                $rootCertificateIsValid = $this->tlsProbe->hasValidCertificate(
                    $domain->domain,
                    $validation['server_ip'],
                );
                $wwwCertificateIsValid = $this->tlsProbe->hasValidCertificate(
                    'www.'.$domain->domain,
                    $validation['server_ip'],
                );
            }

            if ($rootCertificateIsValid && $wwwCertificateIsValid) {
                $domain->forceFill(['ssl_status' => 'ssl_active'])->save();
            } elseif ($domain->ssl_status !== 'ssl_pending') {
                $domain->forceFill(['ssl_status' => 'ssl_pending'])->save();
            }
        }
    }

    private function hasValidPublicCertificate(string $hostname): bool
    {
        foreach ($this->dnsLookup->ipv4($hostname) as $address) {
            if ($this->tlsProbe->hasValidCertificate($hostname, $address)) {
                return true;
            }
        }

        return false;
    }

    private function markConnected(Website $website, WebsiteDomain $domain): void
    {
        DB::transaction(function () use ($website, $domain): void {
            $domain->refresh();
            $primaryExists = $website->domains()->where('is_primary', true)->exists();
            $isPrimary = $domain->is_primary || ! $primaryExists;

            $domain->forceFill([
                'dns_verification_status' => 'connected',
                'connection_status' => 'active',
                'ssl_status' => 'ssl_pending',
                'domain_validated_at' => now(),
                'is_primary' => $isPrimary,
            ])->save();

            if ($isPrimary) {
                $website->forceFill(['primary_domain' => $domain->domain])->save();
            }
        });
    }

    /**
     * @return array{domain: array<string, mixed>, server_ip: string|null, message: string}
     */
    private function verifyNameserverDomain(Website $website, WebsiteDomain $domain): array
    {
        if (! $domain->cloudflare_zone_id) {
            throw new IntegrationException('The Cloudflare zone for this domain is missing.', 422);
        }

        $connectionInfo = $this->legacyDomains->information($website);
        if (in_array($domain->connection_status, ['active', 'connected'], true)) {
            return [
                'domain' => $this->domainInformation($domain),
                'server_ip' => $connectionInfo['server_ip'],
                'message' => 'This domain is already connected.',
            ];
        }

        $expected = array_map(
            static fn (string $nameserver): string => strtolower(rtrim($nameserver, '.')),
            $domain->cloudflare_nameservers ?? [],
        );
        $actualNameservers = array_map(
            static fn (string $nameserver): string => strtolower(rtrim($nameserver, '.')),
            $this->dnsLookup->nameservers($domain->domain),
        );
        $delegated = count($expected) >= 2
            && count(array_diff($expected, $actualNameservers)) === 0
            && count(array_diff($actualNameservers, $expected)) === 0;

        if (! $delegated) {
            return [
                'domain' => $this->domainInformation($domain),
                'server_ip' => $connectionInfo['server_ip'],
                'message' => 'The domain nameservers have not been delegated to Cloudflare yet. We will keep checking automatically.',
            ];
        }

        $zone = $this->cloudflare->zoneDetails($domain->cloudflare_zone_id);
        if (
            strtolower((string) ($zone['name'] ?? '')) !== strtolower($domain->domain)
            || in_array($zone['status'] ?? null, ['deleted', 'moved'], true)
        ) {
            throw new IntegrationException('The Cloudflare zone is not available for this domain.', 409);
        }
        if (($zone['status'] ?? null) !== 'active') {
            return [
                'domain' => $this->domainInformation($domain),
                'server_ip' => $connectionInfo['server_ip'],
                'message' => 'Cloudflare is still activating the zone. We will keep checking automatically.',
            ];
        }

        $serverIp = $connectionInfo['server_ip'];
        if (! is_string($serverIp) || filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new IntegrationException('The website server IP is not configured.', 503);
        }

        $domain->forceFill([
            'connection_status' => 'verification_in_progress',
            'dns_verification_status' => 'verification_in_progress',
        ])->save();

        try {
            $this->cloudflare->createMissingWebsiteDomainTrafficRecords($domain->refresh(), $serverIp);
        } catch (IntegrationException $exception) {
            $domain->forceFill([
                'connection_status' => 'failed',
                'dns_verification_status' => 'failed',
            ])->save();

            throw $exception;
        }

        $this->markConnected($website, $domain);
        $this->resolver->clearCacheForWebsite($website);

        return [
            'domain' => $this->domainInformation($domain->refresh()),
            'server_ip' => $serverIp,
            'message' => 'Nameserver delegation is active. Cloudflare website records are configured and the domain is connected.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function domainInformation(WebsiteDomain $domain): array
    {
        return [
            'id' => $domain->id,
            'domain' => $domain->domain,
            'method' => $domain->method,
            'nameservers' => $domain->cloudflare_nameservers ?? [],
            'is_primary' => $domain->is_primary,
            'dns_verification_status' => $domain->dns_verification_status,
            'connection_status' => $domain->connection_status,
            'ssl_status' => $domain->ssl_status,
            'domain_validated_at' => $domain->domain_validated_at?->toISOString(),
        ];
    }
}
