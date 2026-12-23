<?php

namespace App\Services;

use App\Exceptions\IntegrationException;
use App\Models\Website;
use App\Models\WebsiteDomain;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CloudflareDnsService
{
    private const API_BASE_URL = 'https://api.cloudflare.com/client/v4';

    /**
     * @return array{zone: string, records: array}
     */
    public function records(Website $website): array
    {
        $zone = $this->zoneForWebsite($website);

        return [
            'zone' => $zone['name'],
            'records' => $this->zoneRecords($zone['id']),
        ];
    }

    public function createMissingWebsiteTrafficRecords(Website $website, string $serverIp): void
    {
        if (
            $website->domain_connection_method !== 'NAMESERVER'
            || $website->connection_status !== 'verification_in_progress'
            || ! $website->pending_domain
            || ! $website->cloudflare_zone_id
        ) {
            throw new IntegrationException('A verified nameserver setup is required to configure website DNS.', 422);
        }
        if (filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new IntegrationException('The website server IP is not a valid IPv4 address.', 503);
        }

        $this->ensureWebsiteTrafficRecords(
            $website->cloudflare_zone_id,
            $website->pending_domain,
            $serverIp,
            false,
        );
    }

    public function createMissingWebsiteDomainTrafficRecords(WebsiteDomain $domain, string $serverIp): void
    {
        if (
            $domain->method !== 'NAMESERVER'
            || $domain->connection_status !== 'verification_in_progress'
            || ! $domain->cloudflare_zone_id
        ) {
            throw new IntegrationException('A verified nameserver setup is required to configure website DNS.', 422);
        }
        if (filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new IntegrationException('The website server IP is not a valid IPv4 address.', 503);
        }

        $this->ensureWebsiteTrafficRecords(
            $domain->cloudflare_zone_id,
            $domain->domain,
            $serverIp,
            true,
        );
    }

    public function websiteDomainTrafficIsProxied(WebsiteDomain $domain, string $serverIp): bool
    {
        if ($domain->method !== 'NAMESERVER' || ! $domain->cloudflare_zone_id) {
            return false;
        }

        $zone = $this->zoneDetails($domain->cloudflare_zone_id);
        if (
            strtolower((string) ($zone['name'] ?? '')) !== strtolower($domain->domain)
            || ($zone['status'] ?? null) !== 'active'
        ) {
            return false;
        }

        $records = $this->zoneRecords($domain->cloudflare_zone_id);
        foreach ([$domain->domain, 'www.'.$domain->domain] as $host) {
            $record = collect($records)->first(
                static fn (array $candidate): bool => strtoupper((string) ($candidate['type'] ?? '')) === 'A'
                    && strtolower(rtrim((string) ($candidate['name'] ?? ''), '.')) === strtolower($host),
            );
            if (
                ! is_array($record)
                || ($record['content'] ?? null) !== $serverIp
                || ($record['proxied'] ?? false) !== true
            ) {
                return false;
            }
        }

        return true;
    }

    private function ensureWebsiteTrafficRecords(
        string $zoneId,
        string $domain,
        string $serverIp,
        bool $proxied,
    ): void {
        $zone = $this->zoneDetails($zoneId);
        if (
            strtolower((string) ($zone['name'] ?? '')) !== strtolower($domain)
            || ($zone['status'] ?? null) !== 'active'
        ) {
            throw new IntegrationException('The Cloudflare zone is not active for this domain.', 409);
        }

        $hosts = [$domain, 'www.'.$domain];
        $records = $this->zoneRecords($zoneId);
        $missingHosts = [];

        foreach ($hosts as $host) {
            $hostRecords = collect($records)->filter(
                static fn (array $record): bool => strtolower(rtrim((string) ($record['name'] ?? ''), '.'))
                    === strtolower($host),
            );
            $hasExpectedARecord = false;

            foreach ($hostRecords as $record) {
                $type = strtoupper((string) ($record['type'] ?? ''));
                if ($type === 'A') {
                    if (($record['content'] ?? null) !== $serverIp) {
                        throw new IntegrationException(
                            "Cloudflare already has an A record for {$host} with a different value. Resolve the conflict and retry.",
                            409,
                        );
                    }
                    if (($record['proxied'] ?? false) !== $proxied) {
                        if (! is_string($record['id'] ?? null)) {
                            throw new IntegrationException('Cloudflare returned an invalid website A record.', 502);
                        }
                        $updatedRecord = $this->request(
                            'PUT',
                            '/zones/'.$zoneId.'/dns_records/'.rawurlencode($record['id']),
                            [],
                            [
                                'type' => 'A',
                                'name' => $host,
                                'content' => $serverIp,
                                'ttl' => $record['ttl'] ?? 1,
                                'proxied' => $proxied,
                            ],
                        )['result'] ?? null;
                        if (! is_array($updatedRecord) || ($updatedRecord['proxied'] ?? null) !== $proxied) {
                            throw new IntegrationException('Cloudflare did not confirm the website A record proxy setting.', 502);
                        }
                    }
                    $hasExpectedARecord = true;
                } elseif (in_array($type, ['AAAA', 'CNAME'], true)) {
                    throw new IntegrationException(
                        "Cloudflare already has a {$type} record for {$host}. Resolve the conflict and retry.",
                        409,
                    );
                }
            }

            if (! $hasExpectedARecord) {
                $missingHosts[] = $host;
            }
        }

        foreach ($missingHosts as $host) {
            $record = $this->request('POST', '/zones/'.$zoneId.'/dns_records', [], [
                'type' => 'A',
                'name' => $host,
                'content' => $serverIp,
                'ttl' => 1,
                'proxied' => $proxied,
            ])['result'] ?? null;

            if (
                ! is_array($record)
                || ($record['type'] ?? null) !== 'A'
                || strtolower(rtrim((string) ($record['name'] ?? ''), '.')) !== strtolower($host)
                || ($record['content'] ?? null) !== $serverIp
                || ($record['proxied'] ?? null) !== $proxied
            ) {
                throw new IntegrationException('Cloudflare did not confirm the website A record.', 502);
            }
        }
    }

    /**
     * @return array{id: string, name: string, nameservers: list<string>, status: string|null}
     */
    public function createOrRetrieveZone(string $domain): array
    {
        $response = $this->request('GET', '/zones', ['name' => $domain, 'per_page' => 50]);
        $zone = collect($response['result'] ?? [])
            ->first(fn (array $candidate): bool => ($candidate['name'] ?? null) === $domain);

        if (! is_array($zone)) {
            $zone = $this->request('POST', '/zones', [], [
                'name' => $domain,
                'type' => 'full',
            ])['result'] ?? null;
        }

        if (! is_array($zone) || ! is_string($zone['id'] ?? null)) {
            throw new IntegrationException('Cloudflare did not return a zone for this domain.', 502);
        }

        if (! is_array($zone['name_servers'] ?? null) || count($zone['name_servers']) < 2) {
            $zone = $this->zoneDetails($zone['id']);
        }

        return [
            'id' => $zone['id'],
            'name' => $zone['name'],
            'nameservers' => array_values(array_filter($zone['name_servers'] ?? [], 'is_string')),
            'status' => $zone['status'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function zoneDetails(string $zoneId): array
    {
        $zone = $this->request('GET', '/zones/'.rawurlencode($zoneId))['result'] ?? null;
        if (! is_array($zone)) {
            throw new IntegrationException('Cloudflare did not return the requested zone.', 502);
        }

        return $zone;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function createRecord(Website $website, array $record): array
    {
        $zone = $this->zoneForWebsite($website);
        $payload = $this->recordPayload($zone, $record);
        $this->assertNotDuplicate($zone['id'], $payload);

        return $this->request('POST', '/zones/'.$zone['id'].'/dns_records', [], $payload)['result'];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function updateRecord(Website $website, string $recordId, array $record): array
    {
        $zone = $this->zoneForWebsite($website);
        $payload = $this->recordPayload($zone, $record);
        $records = $this->zoneRecords($zone['id']);
        if (! collect($records)->contains(fn (array $item): bool => ($item['id'] ?? null) === $recordId)) {
            throw new IntegrationException('DNS record was not found in this website’s Cloudflare zone.', 404);
        }
        $this->assertNotDuplicate($zone['id'], $payload, $recordId);

        return $this->request(
            'PUT',
            '/zones/'.$zone['id'].'/dns_records/'.rawurlencode($recordId),
            [],
            $payload,
        )['result'];
    }

    /**
     * @return array{deleted: bool}
     */
    public function deleteRecord(Website $website, string $recordId): array
    {
        $zone = $this->zoneForWebsite($website);
        $records = $this->zoneRecords($zone['id']);
        $recordExists = collect($records)->contains(
            fn (array $record): bool => ($record['id'] ?? null) === $recordId,
        );
        if (! $recordExists) {
            throw new IntegrationException('DNS record was not found in this website’s Cloudflare zone.', 404);
        }

        $this->request('DELETE', '/zones/'.$zone['id'].'/dns_records/'.rawurlencode($recordId));

        return ['deleted' => true];
    }

    /**
     * @return array{id: string, name: string}
     */
    private function zoneForWebsite(Website $website): array
    {
        $primaryDomain = $website->domains->firstWhere('is_primary', true);
        if ($primaryDomain) {
            if (
                $primaryDomain->method !== 'NAMESERVER'
                || ! in_array($primaryDomain->connection_status, ['active', 'connected'], true)
            ) {
                throw new IntegrationException(
                    'DNS management is available only for connected nameserver domains.',
                    403,
                );
            }

            $zoneId = $primaryDomain->cloudflare_zone_id;
        } elseif (
            $website->domain_connection_method === 'NAMESERVER'
            && in_array($website->connection_status, ['active', 'connected'], true)
        ) {
            $zoneId = $website->cloudflare_zone_id;
        } else {
            throw new IntegrationException('DNS management is available only for connected nameserver domains.', 403);
        }

        if (! $zoneId) {
            throw new IntegrationException('The Cloudflare zone for this website domain is missing.', 404);
        }

        $zone = $this->zoneDetails($zoneId);
        if (! is_string($zone['name'] ?? null)) {
            throw new IntegrationException('Cloudflare returned an invalid zone for this website.', 502);
        }

        return ['id' => $zoneId, 'name' => $zone['name']];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function recordPayload(array $zone, array $record): array
    {
        $name = strtolower(trim($record['name']));
        if ($name === '@') {
            $name = $zone['name'];
        } elseif ($name !== $zone['name'] && ! str_ends_with($name, '.'.$zone['name'])) {
            $name .= '.'.$zone['name'];
        }
        if ($name !== $zone['name'] && ! str_ends_with($name, '.'.$zone['name'])) {
            throw new IntegrationException('DNS record names must belong to this Cloudflare zone.', 422);
        }

        $type = $record['type'];
        $data = $record['data'] ?? null;
        if ($type === 'SRV') {
            $prefix = $data['service'].'.'.$data['proto'].'.';
            if ($name === $zone['name']) {
                $name = $prefix.$zone['name'];
            } elseif (! str_starts_with($name, $prefix)) {
                throw new IntegrationException('SRV record names must start with the selected service and protocol.', 422);
            }
            $data = [
                'priority' => $data['priority'],
                'weight' => $data['weight'],
                'port' => $data['port'],
                'target' => $data['target'],
            ];
        }

        $payload = [
            'type' => $type,
            'name' => $name,
            'ttl' => $record['ttl'] ?? 1,
        ];

        if (in_array($type, ['SRV', 'CAA'], true)) {
            $payload['data'] = $data;
        } else {
            $payload['content'] = $record['content'];
        }
        if ($type === 'MX') {
            $payload['priority'] = $record['priority'];
        }
        if (in_array($type, ['A', 'AAAA', 'CNAME'], true)) {
            $payload['proxied'] = (bool) ($record['proxied'] ?? false);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertNotDuplicate(string $zoneId, array $payload, ?string $exceptId = null): void
    {
        $duplicate = collect($this->zoneRecords($zoneId))->contains(
            static fn (array $record): bool => ($record['id'] ?? null) !== $exceptId
                && ($record['type'] ?? null) === $payload['type']
                && strtolower((string) ($record['name'] ?? '')) === strtolower($payload['name'])
                && ($record['content'] ?? null) === ($payload['content'] ?? null)
                && ($record['data'] ?? null) === ($payload['data'] ?? null)
                && ($record['priority'] ?? null) === ($payload['priority'] ?? null),
        );

        if ($duplicate) {
            throw new IntegrationException('An identical DNS record already exists in this zone.', 409);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function zoneRecords(string $zoneId): array
    {
        $records = [];
        $page = 1;
        do {
            $response = $this->request('GET', '/zones/'.$zoneId.'/dns_records', [
                'per_page' => 100,
                'page' => $page,
            ]);
            $pageRecords = $response['result'] ?? [];
            $records = [...$records, ...$pageRecords];
            $totalPages = (int) ($response['result_info']['total_pages'] ?? 0);
            $page++;
        } while ($pageRecords !== [] && ($totalPages > 0 ? $page <= $totalPages : count($pageRecords) === 100));

        return $records;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query = [], array $payload = []): array
    {
        $token = config('services.cloudflare.api_token');
        if (! is_string($token) || trim($token) === '') {
            throw new IntegrationException('Cloudflare DNS is not configured. Set CLOUDFLARE_API_TOKEN on the server.', 503);
        }

        try {
            $request = Http::withToken($token)->acceptJson()->timeout(15);
            $response = match ($method) {
                'GET' => $request->get(self::API_BASE_URL.$path, $query),
                'POST' => $request->post(self::API_BASE_URL.$path, $payload),
                'PUT' => $request->put(self::API_BASE_URL.$path, $payload),
                'DELETE' => $request->delete(self::API_BASE_URL.$path),
                default => throw new \LogicException('Unsupported Cloudflare request method.'),
            };
        } catch (ConnectionException) {
            Log::warning('Cloudflare DNS API could not be reached.');
            throw new IntegrationException('Cloudflare DNS service could not be reached.');
        }

        $data = $response->json();
        if (
            ! $response->successful()
            || ! is_array($data)
            || ($data['success'] ?? false) !== true
        ) {
            $errors = is_array($data['errors'] ?? null) ? $data['errors'] : [];
            $messages = array_filter(array_map(static function (mixed $error): string {
                return is_array($error) && is_string($error['message'] ?? null)
                    ? $error['message']
                    : '';
            }, $errors));
            $statusCode = $response->status();
            $exceptionStatus = match (true) {
                str_contains(strtolower(implode(' ', $messages)), 'already exists') => 409,
                $statusCode === 404 => 404,
                $statusCode === 401 || $statusCode === 403 => 403,
                $statusCode === 400 || $statusCode === 422 => 422,
                default => 502,
            };
            Log::warning('Cloudflare DNS API request failed.', ['status' => $response->status()]);
            throw new IntegrationException(
                $messages !== []
                    ? 'Cloudflare: '.implode(' ', $messages)
                    : 'Cloudflare rejected the DNS request. Check the token permissions and zone.',
                $exceptionStatus,
            );
        }

        return $data;
    }
}
