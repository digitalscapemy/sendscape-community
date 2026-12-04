<?php

namespace App\Services;

/**
 * Thin wrapper over dns_get_record so services that need live DNS answers
 * (Domain Connect discovery, the outbound-URL guard) can be faked in tests.
 */
class DnsLookup
{
    /**
     * Every A and AAAA address a host resolves to, [] when none. An IP
     * literal resolves to itself.
     *
     * @return array<int, string>
     */
    public function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $addresses = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = @dns_get_record($host, $type);
            foreach (is_array($records) ? $records : [] as $record) {
                if (! empty($record[$field])) {
                    $addresses[] = $record[$field];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * TXT string values published at a host, [] when none resolve.
     *
     * @return array<int, string>
     */
    public function txt(string $host): array
    {
        $records = @dns_get_record($host, DNS_TXT);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $record) => $record['txt'] ?? null,
            $records
        )));
    }

    /**
     * MX hosts published at a host (lowercase, no trailing dot), [] when
     * none resolve.
     *
     * @return array<int, string>
     */
    public function mx(string $host): array
    {
        $records = @dns_get_record($host, DNS_MX);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $record) => isset($record['target']) ? rtrim(strtolower($record['target']), '.') : null,
            $records
        )));
    }

    /**
     * CNAME targets published at a host (lowercase, no trailing dot), []
     * when none resolve.
     *
     * @return array<int, string>
     */
    public function cname(string $host): array
    {
        $records = @dns_get_record($host, DNS_CNAME);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $record) => isset($record['target']) ? rtrim(strtolower($record['target']), '.') : null,
            $records
        )));
    }
}
