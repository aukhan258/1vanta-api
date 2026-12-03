<?php

namespace App\Services;

use App\Exceptions\IntegrationException;
use App\Models\Website;

class WebsiteDomainService
{
    public function __construct(
        private CloudflareDnsService $cloudflare,
        private WebsiteDnsLookupService $dnsLookup,
        private WebsiteResolverService $resolver,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function information(Website $website): array
    {
        return [
            'domain' => $website->domain,
            'pending_domain' => $website->pending_domain,
            'method' => $website->domain_connection_method,
            'nameservers' => $website->cloudflare_nameservers ?? [],
            'dns_verification_status' => $website->dns_verification_status,
            'connection_status' => $website->connection_status,
            'server_ip' => $this->serverIp(),
            'cloudflare_configured' => filled(config('services.cloudflare.api_token')),
        ];
    }

    /**
     * @return array{connection: array<string, mixed>, message: string}
     */
    public function connect(Website $website, string $domain, string $method): array
    {
        if ($website->connection_status === 'connected') {
            throw new IntegrationException('A domain is already connected to this website.', 409);
        }

        if ($method === 'A_RECORD' && $this->serverIp() === null) {
            throw new IntegrationException('The website server IP is not configured. Set WEBSITE_SERVER_IP or use a public WEBSITE_PUBLIC_HOST.', 503);
        }

        $zone = $method === 'NAMESERVER'
            ? $this->cloudflare->createOrRetrieveZone($domain)
            : null;
        $nameservers = $zone['nameservers'] ?? [];

        if ($method === 'NAMESERVER' && count($nameservers) < 2) {
            throw new IntegrationException('Cloudflare did not return the nameservers for this domain zone.', 502);
        }

        $website->forceFill([
            'pending_domain' => $domain,
            'domain_connection_method' => $method,
            'cloudflare_zone_id' => $zone['id'] ?? null,
            'cloudflare_nameservers' => $nameservers,
            'dns_verification_status' => 'pending',
            'connection_status' => 'pending',
        ])->save();

        return [
            'connection' => $this->information($website->refresh()),
            'message' => $method === 'NAMESERVER'
                ? 'Update the nameservers at your domain registrar, then verify the delegation here.'
                : 'Add the two A records at your current DNS provider, then verify them here.',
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

        if ($website->connection_status === 'connected') {
            return [
                'connection' => $this->information($website),
                'message' => 'This domain is already connected.',
            ];
        }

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

            throw $exception;
        }

        if ($connected) {
            $website->forceFill([
                'domain' => $website->pending_domain,
                'pending_domain' => null,
                'connection_status' => 'connected',
                'dns_verification_status' => 'connected',
            ])->save();
            $this->resolver->clearCacheForWebsite($website);
        } else {
            $status = $failed ? 'failed' : 'pending';
            $website->forceFill([
                'connection_status' => $status,
                'dns_verification_status' => $status,
            ])->save();
        }

        return [
            'connection' => $this->information($website->refresh()),
            'message' => $message,
        ];
    }

    private function verifyARecords(Website $website): array
    {
        $serverIp = $this->serverIp();
        if ($serverIp === null) {
            throw new IntegrationException('The website server IP is not configured.', 503);
        }

        $domain = $website->pending_domain;
        $rootMatches = $this->dnsLookup->ipv4($domain) === [$serverIp];
        $wwwMatches = $this->dnsLookup->ipv4('www.'.$domain) === [$serverIp];

        if ($rootMatches && $wwwMatches) {
            return [true, 'Both DNS records point to the website server. The domain is connected.', false];
        }

        return [
            false,
            'The root and www A records do not both point to the expected server IP yet. DNS changes can take up to 48 hours to propagate.',
            false,
        ];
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
        $configuredIp = config('services.website.server_ip');
        if (is_string($configuredIp) && filter_var($configuredIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $configuredIp;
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
            return $hostname;
        }

        $resolved = gethostbyname($hostname);

        return $resolved !== $hostname
            && filter_var(
                $resolved,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            )
            ? $resolved
            : null;
    }
}
