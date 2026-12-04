<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class DomainConnectKeysCommandTest extends TestCase
{
    public function test_prints_a_usable_keypair_and_txt_records(): void
    {
        $this->assertSame(0, Artisan::call('domain-connect:keys'));
        $output = Artisan::output();

        // The env line decodes to a parseable RSA private key.
        $this->assertMatchesRegularExpression('/DOMAIN_CONNECT_PRIVATE_KEY=(\S+)/', $output);
        preg_match('/DOMAIN_CONNECT_PRIVATE_KEY=(\S+)/', $output, $m);
        $private = openssl_pkey_get_private(base64_decode($m[1], true) ?: '');
        $this->assertNotFalse($private);

        // TXT records: spec multi-part format, each within the 255-char limit,
        // and the reassembled chunks match the actual public key.
        preg_match_all('/^p=(\d+),a=RS256,d=([A-Za-z0-9+\/=]+)\r?$/m', $output, $txt, PREG_SET_ORDER);
        $this->assertNotEmpty($txt);

        $reassembled = '';
        foreach ($txt as $i => $record) {
            $this->assertSame($i + 1, (int) $record[1]);
            $this->assertLessThanOrEqual(255, strlen($record[0]));
            $reassembled .= $record[2];
        }

        $publicPem = openssl_pkey_get_details($private)['key'];
        $expected = preg_replace('/\s+|-----(BEGIN|END) PUBLIC KEY-----/', '', $publicPem);
        $this->assertSame($expected, $reassembled);
    }
}
