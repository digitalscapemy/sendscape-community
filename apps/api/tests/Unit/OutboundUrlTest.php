<?php

namespace Tests\Unit;

use App\Exceptions\UnsafeUrl;
use App\Services\DnsLookup;
use App\Support\OutboundUrl;
use Tests\TestCase;

class OutboundUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return match ($host) {
                    'example.com', 'hooks.example.com' => ['93.184.216.34'],
                    'v6.example.com' => ['2606:4700::6810:84e5'],
                    'internal.example.com' => ['10.0.0.5'],
                    'mixed.example.com' => ['93.184.216.34', '192.168.1.9'],
                    'meta.example.com' => ['169.254.169.254'],
                    'mapped.example.com' => ['::ffff:10.0.0.5'],
                    'cgnat.example.com' => ['100.64.1.1'],
                    'nowhere.example.com' => [],
                    default => [],
                };
            }
        });
    }

    protected function rejects(string $url): void
    {
        try {
            OutboundUrl::assertSafe($url);
            $this->fail("expected {$url} to be rejected");
        } catch (UnsafeUrl) {
            $this->assertTrue(true);
        }
    }

    public function test_public_https_urls_pass(): void
    {
        OutboundUrl::assertSafe('https://example.com/hooks');
        OutboundUrl::assertSafe('https://hooks.example.com:8443/x?y=1');
        OutboundUrl::assertSafe('https://v6.example.com/');
        $this->assertTrue(true);
    }

    public function test_private_loopback_metadata_and_mapped_addresses_are_rejected(): void
    {
        foreach ([
            'http://example.com/hooks',          // https only outside local
            'https://internal.example.com/',     // 10/8
            'https://mixed.example.com/',        // ANY private answer fails
            'https://meta.example.com/',         // cloud metadata
            'https://mapped.example.com/',       // ::ffff:10.0.0.5
            'https://cgnat.example.com/',        // 100.64/10
            'https://localhost/',
            'https://backend/',                  // no dot - a swarm service name
            'https://db.internal/',
            'https://10.0.0.5/',
            'https://[::1]/',
            'https://127.0.0.1/',
            'https://user:pass@example.com/',
            'https://example.com/#frag',
            'https://example.com:5432/',
            'https://nowhere.example.com/',
            'not a url',
        ] as $url) {
            $this->rejects($url);
        }
    }

    public function test_is_public_ip(): void
    {
        $this->assertTrue(OutboundUrl::isPublicIp('93.184.216.34'));
        $this->assertTrue(OutboundUrl::isPublicIp('2606:4700::1'));
        foreach (['10.1.2.3', '172.16.0.1', '192.168.0.1', '127.0.0.1', '169.254.169.254', '0.0.0.0', '224.0.0.1', '100.64.0.1', '::1', 'fe80::1', 'fc00::1', '::ffff:192.168.0.1'] as $ip) {
            $this->assertFalse(OutboundUrl::isPublicIp($ip), $ip);
        }
    }
}
