<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\DnsLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Domain Connect availability endpoint: discovery via the _domainconnect TXT,
 * the provider settings + template-support checks, and the signed apply URL.
 * Every failure mode must read as "unsupported" - never an error - because
 * manual DNS records remain the fallback.
 */
class DomainConnectTest extends TestCase
{
    use RefreshDatabase;

    /** Fake DNS answers, host => TXT values. */
    public array $txt = [];

    /** A/AAAA answers by host; anything unlisted resolves to a public IP. */
    public array $addresses = [];

    /** Hosts the service actually looked up. */
    public array $txtQueries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->txt = [];
        $this->txtQueries = [];

        $test = $this;
        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(protected $test) {}

            public function txt(string $host): array
            {
                $this->test->txtQueries[] = $host;

                return $this->test->txt[$host] ?? [];
            }

            public function addresses(string $host): array
            {
                return $this->test->addresses[$host] ?? ['93.184.216.34'];
            }
        });

        config(['services.domain_connect.private_key' => base64_encode(
            file_get_contents(base_path('tests/Fixtures/domain-connect-test-key.pem'))
        )]);
    }

    protected function makeDomain(?User $user = null): Domain
    {
        $user ??= User::factory()->create();

        return Domain::create([
            'user_id' => $user->id,
            'domain' => 'kites.my',
            'dkim_tokens' => ['t1', 't2', 't3'],
            'mail_from_domain' => 'send.kites.my',
            'verification_status' => 'pending',
        ]);
    }

    protected function fakeSupportedProvider(): void
    {
        $this->txt['_domainconnect.kites.my'] = ['api.dnsprovider.test'];

        Http::fake([
            'api.dnsprovider.test/v2/kites.my/settings' => Http::response([
                'providerId' => 'DNSProvider.test',
                'providerName' => 'dnsprovider',
                'providerDisplayName' => 'Cloudflare',
                'urlControlPanel' => 'https://dash.dnsprovider.test/manage',
                'urlSyncUX' => 'https://sync.dnsprovider.test',
            ]),
            'api.dnsprovider.test/v2/domainTemplates/providers/sendscape.ai/services/email' => Http::response([]),
        ]);
    }

    public function test_supported_provider_returns_signed_apply_url(): void
    {
        $domain = $this->makeDomain();
        $this->fakeSupportedProvider();

        Sanctum::actingAs($domain->user);
        $data = $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->json('data');

        $this->assertTrue($data['supported']);
        $this->assertSame('Cloudflare', $data['provider_name']); // providerDisplayName wins over providerName
        $this->assertSame('dnsprovider.test', $data['provider_id']); // lowercased providerId
        $this->assertSame('https://dash.dnsprovider.test/manage', $data['url_control_panel']);

        $url = $data['url'];
        $this->assertStringStartsWith(
            'https://sync.dnsprovider.test/v2/domainTemplates/providers/sendscape.ai/services/email/apply?',
            $url
        );

        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('kites.my', $params['domain']);
        $this->assertSame('t1', $params['dkim1']);
        $this->assertSame('t2', $params['dkim2']);
        $this->assertSame('t3', $params['dkim3']);
        // No mailfrom variable: the registry template hardcodes the "send" host.
        $this->assertArrayNotHasKey('mailfrom', $params);
        $this->assertSame(config('services.ses.region'), $params['region']);
        $this->assertStringContainsString("/user/domains/{$domain->id}?dc=done", $params['redirect_uri']);
        $this->assertSame('dck1', $params['key']);
        $this->assertNotSame('', $params['sig']);
    }

    public function test_malaysia_domain_gets_the_regional_template_without_a_region_param(): void
    {
        $domain = $this->makeDomain();
        $domain->forceFill(['region' => 'ap-southeast-5'])->save();
        $this->txt['_domainconnect.kites.my'] = ['api.dnsprovider.test'];

        Http::fake([
            'api.dnsprovider.test/v2/kites.my/settings' => Http::response([
                'providerName' => 'cloudflare',
                'urlSyncUX' => 'https://sync.dnsprovider.test',
            ]),
            'api.dnsprovider.test/v2/domainTemplates/providers/sendscape.ai/services/email-my' => Http::response([]),
            'api.dnsprovider.test/v2/domainTemplates/providers/sendscape.ai/services/email' => Http::response([], 404),
        ]);

        Sanctum::actingAs($domain->user);
        $url = $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertJsonPath('data.supported', true)
            ->json('data.url');

        $this->assertStringStartsWith(
            'https://sync.dnsprovider.test/v2/domainTemplates/providers/sendscape.ai/services/email-my/apply?',
            $url
        );
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertArrayNotHasKey('region', $params);
        $this->assertSame('t1', $params['dkim1']);
    }

    public function test_malaysia_domain_has_no_button_until_the_provider_onboards_its_template(): void
    {
        $domain = $this->makeDomain();
        $domain->forceFill(['region' => 'ap-southeast-5'])->save();
        $this->txt['_domainconnect.kites.my'] = ['api.dnsprovider.test'];

        Http::fake([
            'api.dnsprovider.test/v2/kites.my/settings' => Http::response(['urlSyncUX' => 'https://sync.dnsprovider.test']),
            // Only the base template is onboarded (today's Cloudflare state).
            'api.dnsprovider.test/v2/domainTemplates/providers/sendscape.ai/services/email-my' => Http::response([], 404),
            'api.dnsprovider.test/v2/domainTemplates/providers/sendscape.ai/services/email' => Http::response([]),
        ]);

        Sanctum::actingAs($domain->user);
        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertExactJson(['data' => ['supported' => false]]);
    }

    public function test_minimal_provider_settings_still_supported(): void
    {
        // A provider that omits the optional fields (providerDisplayName,
        // providerId, urlControlPanel) must still work - matching stale cache
        // entries and sparse implementations.
        $domain = $this->makeDomain();
        $this->txt['_domainconnect.kites.my'] = ['api.dnsprovider.test'];

        Http::fake([
            'api.dnsprovider.test/v2/kites.my/settings' => Http::response([
                'providerName' => 'SomeDNS',
                'urlSyncUX' => 'https://sync.dnsprovider.test',
            ]),
            'api.dnsprovider.test/v2/domainTemplates/*' => Http::response([]),
        ]);

        Sanctum::actingAs($domain->user);
        $data = $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->json('data');

        $this->assertTrue($data['supported']);
        $this->assertSame('SomeDNS', $data['provider_name']);
        $this->assertNull($data['provider_id']);
        $this->assertNull($data['url_control_panel']);
    }

    public function test_no_domainconnect_txt_means_unsupported(): void
    {
        $domain = $this->makeDomain();
        Http::fake();

        Sanctum::actingAs($domain->user);
        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertJsonPath('data.supported', false);

        Http::assertNothingSent();
    }

    public function test_provider_without_our_template_means_unsupported(): void
    {
        $domain = $this->makeDomain();
        $this->txt['_domainconnect.kites.my'] = ['api.dnsprovider.test'];

        Http::fake([
            'api.dnsprovider.test/v2/kites.my/settings' => Http::response([
                'providerName' => 'Cloudflare',
                'urlSyncUX' => 'https://sync.dnsprovider.test',
            ]),
            'api.dnsprovider.test/v2/domainTemplates/*' => Http::response([], 404),
        ]);

        Sanctum::actingAs($domain->user);
        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertJsonPath('data.supported', false);
    }

    public function test_an_endpoint_on_a_private_address_is_never_fetched(): void
    {
        // _domainconnect TXT is customer-controlled: pointing it at the cloud
        // metadata service or a Docker-internal host must not make us call it.
        $this->txt['_domainconnect.kites.my'] = ['internal.attacker.test'];
        $this->addresses['internal.attacker.test'] = ['169.254.169.254'];
        Http::fake();

        $user = User::factory()->create();
        $domain = $this->makeDomain($user);
        Sanctum::actingAs($user);

        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()->assertJsonPath('data.supported', false);
        Http::assertNothingSent();
    }

    public function test_settings_endpoint_failure_means_unsupported(): void
    {
        $domain = $this->makeDomain();
        $this->txt['_domainconnect.kites.my'] = ['api.dnsprovider.test'];

        Http::fake(['api.dnsprovider.test/*' => Http::response([], 500)]);

        Sanctum::actingAs($domain->user);
        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertJsonPath('data.supported', false);
    }

    public function test_missing_signing_key_short_circuits(): void
    {
        config(['services.domain_connect.private_key' => null]);

        $domain = $this->makeDomain();
        $this->fakeSupportedProvider();

        Sanctum::actingAs($domain->user);
        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertJsonPath('data.supported', false);

        $this->assertSame([], $this->txtQueries);
        Http::assertNothingSent();
    }

    public function test_fewer_than_three_dkim_tokens_means_unsupported(): void
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'kites.my',
            'verification_status' => 'pending',
        ]);
        $this->fakeSupportedProvider();

        Sanctum::actingAs($user);
        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertJsonPath('data.supported', false);

        $this->assertSame([], $this->txtQueries);
    }

    public function test_discovery_is_cached_across_requests(): void
    {
        $domain = $this->makeDomain();
        $this->fakeSupportedProvider();

        Sanctum::actingAs($domain->user);
        $this->getJson("/api/domains/{$domain->id}/domain-connect")->assertOk();
        $this->getJson("/api/domains/{$domain->id}/domain-connect")
            ->assertOk()
            ->assertJsonPath('data.supported', true);

        // Settings + support check hit once, not per request.
        Http::assertSentCount(2);
        $this->assertCount(1, $this->txtQueries);
    }

    public function test_other_users_domain_is_forbidden(): void
    {
        $domain = $this->makeDomain();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/domains/{$domain->id}/domain-connect")->assertNotFound();
    }
}
