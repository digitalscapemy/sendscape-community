<?php

namespace App\Support;

use App\Exceptions\UnsafeUrl;
use App\Services\DnsLookup;

/**
 * SSRF guard for customer URLs the platform connects to (webhook POSTs,
 * attachment `path` fetches). The worker sits on the
 * same Docker overlay network as Postgres, the SMTP daemon and the backend
 * itself, and the VPS has a cloud metadata endpoint - so a customer URL is
 * checked at registration AND before every delivery attempt (a host that
 * resolved public yesterday can resolve to 10.0.0.x today: DNS rebinding).
 */
final class OutboundUrl
{
    /**
     * Returns the vetted addresses, so a caller can pin the connection to
     * them (see curlResolve) instead of letting cURL resolve the name again.
     *
     * @return list<string>
     *
     * @throws UnsafeUrl
     */
    public static function assertSafe(string $url, string $noun = 'Webhook URLs'): array
    {
        $parts = parse_url($url);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new UnsafeUrl('The URL must be absolute, e.g. https://example.com/webhooks/sendscape.');
        }

        $scheme = strtolower($parts['scheme']);
        $local = app()->environment('local');

        if ($scheme !== 'https' && ! ($local && $scheme === 'http')) {
            throw new UnsafeUrl("{$noun} must use https.");
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrl('The URL must not contain credentials.');
        }

        if (isset($parts['fragment'])) {
            throw new UnsafeUrl('The URL must not contain a fragment.');
        }

        if (isset($parts['port']) && ! $local && ! in_array($parts['port'], [443, 8443], true)) {
            throw new UnsafeUrl("{$noun} must use port 443 or 8443.");
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        if ($host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.home.arpa')
            || ! str_contains($host, '.')) {
            throw new UnsafeUrl('The URL must use a public hostname.');
        }

        $addresses = app(DnsLookup::class)->addresses($host);
        if ($addresses === []) {
            throw new UnsafeUrl("The hostname {$host} does not resolve.");
        }

        foreach ($addresses as $address) {
            if (! self::isPublicIp($address)) {
                throw new UnsafeUrl('The URL must resolve to a public IP address.');
            }
        }

        return array_values($addresses);
    }

    /**
     * Http::withOptions() options that pin $url's host to the addresses
     * assertSafe() vetted - closes the DNS-rebinding gap between the check
     * and the connection.
     *
     * @param  list<string>  $addresses
     */
    public static function pinned(string $url, array $addresses): array
    {
        $parts = parse_url($url);
        $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'http' ? 80 : 443);
        $ips = implode(',', array_map(fn ($ip) => str_contains($ip, ':') ? "[$ip]" : $ip, $addresses));

        // Pin every spelling cURL might look up - the host exactly as written
        // and with/without a trailing dot - or "example.com." would miss an
        // entry made for "example.com" and resolve freshly.
        $bare = strtolower(rtrim($parts['host'], '.'));
        $hosts = array_unique([$parts['host'], $bare, "$bare."]);

        return ['curl' => [CURLOPT_RESOLVE => array_map(fn ($h) => "$h:$port:$ips", array_values($hosts))]];
    }

    public static function isPublicIp(string $ip): bool
    {
        $ip = strtolower(trim($ip));

        // IPv4-mapped IPv6 (::ffff:10.0.0.5) is the IPv4 address in disguise.
        if (str_starts_with($ip, '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);

            // Not covered by PHP's flags: CGNAT 100.64.0.0/10, multicast 224.0.0.0/4.
            if (($long & 0xFFC00000) === 0x64400000 || ($long & 0xF0000000) === 0xE0000000) {
                return false;
            }
        }

        return true;
    }
}
