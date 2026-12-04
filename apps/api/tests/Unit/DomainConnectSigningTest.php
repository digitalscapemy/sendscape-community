<?php

namespace Tests\Unit;

use App\Models\Domain;
use App\Services\DomainConnectService;
use Tests\TestCase;

/**
 * The apply-URL signature must verify against the public half of the signing
 * key over exactly the query string minus the sig/key params - that is what
 * DNS providers (Cloudflare) check against our published TXT key.
 */
class DomainConnectSigningTest extends TestCase
{
    public function test_apply_url_signature_verifies_with_the_public_key(): void
    {
        $privatePem = file_get_contents(base_path('tests/Fixtures/domain-connect-test-key.pem'));
        $publicPem = file_get_contents(base_path('tests/Fixtures/domain-connect-test-key.pub'));

        config(['services.domain_connect.private_key' => base64_encode($privatePem)]);

        $domain = new Domain([
            'domain' => 'kites.my',
            'dkim_tokens' => ['t1', 't2', 't3'],
            'mail_from_domain' => 'send.kites.my',
        ]);
        $domain->id = 42;

        $url = app(DomainConnectService::class)->buildApplyUrl($domain, 'https://sync.example.test');

        $this->assertNotNull($url);

        // Per spec: signature covers everything after "?" except sig and key,
        // which are appended last.
        $query = parse_url($url, PHP_URL_QUERY);
        $this->assertMatchesRegularExpression('/&sig=[^&]+&key=[^&]+$/', $query);

        [$signedPart] = explode('&sig=', $query);
        parse_str($query, $params);

        $this->assertSame(1, openssl_verify(
            $signedPart,
            base64_decode($params['sig']),
            openssl_pkey_get_public($publicPem),
            OPENSSL_ALGO_SHA256
        ));

        $this->assertArrayNotHasKey('mailfrom', $params);
        $this->assertStringContainsString('/user/domains/42?dc=done', $params['redirect_uri']);
    }

    public function test_unparseable_private_key_yields_no_url(): void
    {
        config(['services.domain_connect.private_key' => base64_encode('not a key')]);

        $domain = new Domain([
            'domain' => 'kites.my',
            'dkim_tokens' => ['t1', 't2', 't3'],
        ]);
        $domain->id = 42;

        $this->assertNull(
            app(DomainConnectService::class)->buildApplyUrl($domain, 'https://sync.example.test')
        );
    }
}
