<?php

namespace App\Services;

class WebsiteDnsLookupService
{
    /**
     * @return list<string>
     */
    public function ipv4(string $hostname): array
    {
        $records = dns_get_record($hostname, DNS_A);
        $addresses = array_map(
            static fn (array $record): string => $record['ip'],
            array_filter($records ?: [], static fn (array $record): bool => isset($record['ip'])),
        );

        return array_values(array_unique($addresses));
    }

    /**
     * @return list<string>
     */
    public function nameservers(string $hostname): array
    {
        $records = dns_get_record($hostname, DNS_NS);
        $nameservers = array_map(
            static fn (array $record): string => strtolower(rtrim($record['target'], '.')),
            array_filter($records ?: [], static fn (array $record): bool => isset($record['target'])),
        );

        return array_values(array_unique($nameservers));
    }
}
