<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Support\SesRegions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Multi-region sending domains: the add-domain region picker, the nearest
 * region default, every SES call going to the domain's own region, custom
 * return-path, and the per-domain click-tracking configuration set.
 */
class DomainRegionTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<int, mixed>> [op, region, ...args] */
    public array $calls = [];

    /** @var array<int, string> CNAME targets the fake DNS answers with. */
    public array $cnames = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ses.region' => 'ap-southeast-1',
            'services.ses.account_id' => '123456789012',
            'services.ses.configuration_set' => null,
            'services.sns.topic_arn' => 'arn:aws:sns:ap-southeast-1:123456789012:events',
            'ses_regions.enabled' => ['ap-southeast-1', 'ap-northeast-1', 'sa-east-1'],
            'ses_regions.regions.ap-northeast-1.sns_topic_arn' => 'arn:aws:sns:ap-northeast-1:123456789012:events',
            'ses_regions.regions.sa-east-1.sns_topic_arn' => 'arn:aws:sns:sa-east-1:123456789012:events',
        ]);

        $test = $this;

        $this->app->instance(SesClient::class, new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            protected function log(string $op, ...$args): void
            {
                $this->test->calls[] = [$op, $this->region(), ...$args];
            }

            public function createDomainIdentity(string $domain): array
            {
                $this->log('create', $domain);

                return ['tokens' => ['t1', 't2', 't3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void
            {
                $this->log('mail_from', $domain, $mailFromDomain);
            }

            public function setNotificationTopics(string $domain): bool
            {
                $this->log('topics', $domain);

                return true;
            }

            public function ensureTenant(string $tenantName): bool
            {
                $this->log('tenant', $tenantName);

                return true;
            }

            public function associateIdentityWithTenant(string $tenantName, string $domain): bool
            {
                $this->log('associate', $tenantName, $domain);

                return true;
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void
            {
                $this->log('dissociate', $tenantName, $domain);
            }

            public function putTenantSuppressionAttributes(string $tenantName, string $scope = 'TENANT', array $reasons = ['BOUNCE', 'COMPLAINT']): bool
            {
                $this->log('scope', $tenantName, $scope);

                return true;
            }

            public function associateConfigSetWithTenant(string $tenantName, ?string $name = null): bool
            {
                $this->log('associate_set', $tenantName, $name);

                return true;
            }

            public function getIdentity(string $domain): array
            {
                $this->log('get', $domain);

                return ['verified' => true, 'dkim_status' => 'SUCCESS', 'tokens' => ['t1', 't2', 't3'], 'mail_from_domain' => null, 'mail_from_status' => null];
            }

            public function deleteEmailIdentity(string $domain): void
            {
                $this->log('delete', $domain);
            }

            public function ensureConfigurationSet(string $name): string
            {
                $this->log('ensure_set', $name);

                return 'created';
            }

            public function ensureEventDestination(string $name, string $topicArn, array $types = self::EVENT_TYPES): string
            {
                $this->log('destination', $name, $topicArn);

                return 'created';
            }

            public function putTrackingDomain(string $name, string $redirectDomain): void
            {
                $this->log('tracking_domain', $name, $redirectDomain);
            }

            public function dissociateConfigSetFromTenant(string $tenantName, string $name): void
            {
                $this->log('dissociate_set', $tenantName, $name);
            }

            public function deleteConfigurationSet(string $name): void
            {
                $this->log('delete_set', $name);
            }

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->log('send', $tenantName, $options['configuration_set'] ?? null);

                return 'msg-'.count($this->test->calls);
            }

            public function unsuppress(string $address, ?string $tenantName = null): bool
            {
                $this->log('unsuppress', $address, $tenantName);

                return true;
            }
        });

        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(protected $test) {}

            public function cname(string $host): array
            {
                return $this->test->cnames;
            }
        });
    }

    /** @return array<int, array<int, mixed>> */
    protected function callsFor(string $op): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c[0] === $op));
    }

    public function test_regions_endpoint_lists_every_region_and_recommends_the_closest_enabled_one(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['country' => 'JP'])->save();
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/domains/regions')->assertOk();

        $this->assertSame('ap-northeast-1', $response->json('recommended'));
        $regions = collect($response->json('data'))->keyBy('id');
        $this->assertSame(['ap-southeast-1', 'ap-southeast-5', 'ap-northeast-1', 'us-east-1', 'eu-west-1', 'sa-east-1'], $regions->keys()->all());
        $this->assertSame('MY', $regions['ap-southeast-5']['flag']);
        $this->assertSame('Malaysia', $regions['ap-southeast-5']['label']);
        $this->assertTrue($regions['sa-east-1']['enabled']);
        $this->assertFalse($regions['us-east-1']['enabled']);
        $this->assertSame('BR', $regions['sa-east-1']['flag']);
    }

    public function test_recommendation_falls_back_when_the_closest_region_is_not_enabled(): void
    {
        $this->assertSame('sa-east-1', SesRegions::recommendedFor('BR'));
        $this->assertSame('ap-southeast-1', SesRegions::recommendedFor('MY'));
        $this->assertSame('ap-southeast-1', SesRegions::recommendedFor(null));
        // US -> us-east-1 is off; next is eu-west-1 (off), then sa-east-1.
        $this->assertSame('sa-east-1', SesRegions::recommendedFor('US'));

        config(['ses_regions.enabled' => []]);
        $this->assertSame('ap-southeast-1', SesRegions::recommendedFor('JP'));
        $this->assertSame(['ap-southeast-1'], SesRegions::enabled());
    }

    public function test_malaysian_customers_get_malaysia_once_it_is_enabled(): void
    {
        config(['ses_regions.enabled' => ['ap-southeast-5']]);

        $this->assertSame('ap-southeast-5', SesRegions::recommendedFor('MY'));
        $this->assertSame('ap-southeast-5', SesRegions::recommendedFor('bn'));
        $this->assertSame('ap-southeast-1', SesRegions::recommendedFor('SG'));
        $this->assertSame('ap-southeast-1', SesRegions::recommendedFor('ID'));
    }

    public function test_a_domain_is_created_in_the_picked_region_with_a_regional_mx(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $data = $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'tokyo.example', 'region' => 'ap-northeast-1'])
            ->assertCreated()
            ->json('data');

        $this->assertSame('ap-northeast-1', $data['region']);
        $this->assertSame('Tokyo', $data['region_label']);
        $mx = collect($data['dns_records'])->firstWhere('type', 'MX');
        $this->assertSame('feedback-smtp.ap-northeast-1.amazonses.com', $mx['value']);

        foreach (['create', 'mail_from', 'topics', 'tenant', 'associate'] as $op) {
            $this->assertSame('ap-northeast-1', $this->callsFor($op)[0][1] ?? null, $op);
        }

        // Tenant stamps for a non-default region live in user_ses_regions,
        // the default-region columns stay untouched.
        $user->refresh();
        $this->assertNull($user->ses_tenant_at);
        $this->assertNotNull($user->sesStamps('ap-northeast-1')['tenant_at']);
        $this->assertSame('TENANT', $user->sesStamps('ap-northeast-1')['suppression_scope']);
        $this->assertSame(['ap-northeast-1'], $user->sesTenantRegions());
    }

    public function test_without_a_region_the_domain_goes_to_the_accounts_closest_region(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['country' => 'BR'])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'loja.example'])->assertCreated()->assertJsonPath('data.region', 'sa-east-1');
    }

    public function test_a_region_that_is_not_enabled_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'va.example', 'region' => 'us-east-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('region');

        $this->assertSame([], $this->callsFor('create'));
    }

    public function test_superadmin_can_close_and_reopen_a_region_for_new_domains(): void
    {
        $admin = User::factory()->superadmin()->create();
        $customer = User::factory()->create();
        Domain::create(['user_id' => $customer->id, 'domain' => 'old.example', 'region' => 'sa-east-1']);

        Sanctum::actingAs($admin);
        $this->patchJson('/api/superadmin/regions/sa-east-1', ['accepts_new_domains' => false])
            ->assertOk()
            ->assertJsonFragment(['id' => 'sa-east-1', 'enabled' => false, 'accepts_new_domains' => false, 'enabled_by_env' => true, 'domains' => 1]);
        $this->assertFalse(SesRegions::isEnabled('sa-east-1'));

        Sanctum::actingAs($customer);
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'loja.example', 'region' => 'sa-east-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('region');

        // Back to following env (null), then switched on for a region env leaves off.
        Sanctum::actingAs($admin);
        $this->patchJson('/api/superadmin/regions/sa-east-1', ['accepts_new_domains' => null])->assertOk();
        $this->assertTrue(SesRegions::isEnabled('sa-east-1'));
        $this->patchJson('/api/superadmin/regions/us-east-1', ['accepts_new_domains' => true])->assertOk();
        $this->assertTrue(SesRegions::isEnabled('us-east-1'));
    }

    public function test_operator_moves_a_domain_to_another_region_keeping_the_row(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $customer = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $customer->id, 'domain' => 'shop.example', 'region' => 'sa-east-1',
            'verification_status' => 'verified', 'sending_enabled' => true, 'dkim_tokens' => ['o1', 'o2', 'o3'],
            'mail_from_domain' => 'bounce.shop.example', 'mail_from_status' => 'success',
        ]);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/users/{$customer->id}/domains/{$domain->id}/move-region", ['region' => 'ap-northeast-1'])
            ->assertOk()
            ->assertJsonPath('data.id', $domain->id)
            ->assertJsonPath('data.region', 'ap-northeast-1');

        $fresh = $domain->fresh();
        $this->assertSame('ap-northeast-1', $fresh->region);
        $this->assertSame('pending', $fresh->verification_status);
        $this->assertFalse((bool) $fresh->sending_enabled);
        $this->assertSame(['t1', 't2', 't3'], $fresh->dkim_tokens);
        // The custom return path survives the move.
        $this->assertSame('bounce.shop.example', $fresh->mail_from_domain);

        $this->assertSame([['create', 'ap-northeast-1', 'shop.example']], $this->callsFor('create'));
        $this->assertSame('sa-east-1', $this->callsFor('delete')[0][1] ?? null);

        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\DomainRegionMoved::class);
        $this->assertDatabaseHas('security_events', ['event' => 'admin.domain_region_moved']);
    }

    public function test_a_move_to_the_same_region_or_with_receiving_on_is_refused(): void
    {
        $customer = User::factory()->create();
        $domain = Domain::create(['user_id' => $customer->id, 'domain' => 'shop.example', 'region' => 'sa-east-1']);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$customer->id}/domains/{$domain->id}/move-region", ['region' => 'sa-east-1'])->assertStatus(422);

        $domain->forceFill(['inbound_enabled' => true])->save();
        $this->postJson("/api/superadmin/users/{$customer->id}/domains/{$domain->id}/move-region", ['region' => 'ap-northeast-1'])->assertStatus(422);

        $this->assertSame([], $this->callsFor('create'));
    }

    public function test_superadmin_lists_a_regions_domains_paid_first(): void
    {
        $free = User::factory()->create(['plan' => 'free']);
        $paid = User::factory()->create(['plan' => 'starter']);
        Domain::create(['user_id' => $free->id, 'domain' => 'a-free.example', 'region' => 'sa-east-1']);
        Domain::create(['user_id' => $paid->id, 'domain' => 'z-paid.example', 'region' => 'sa-east-1']);
        Domain::create(['user_id' => $paid->id, 'domain' => 'other.example', 'region' => 'ap-northeast-1']);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson('/api/superadmin/regions/sa-east-1/domains')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.domain', 'z-paid.example')
            ->assertJsonPath('data.0.user.plan', 'starter');
    }

    public function test_bulk_move_previews_then_moves_paid_domains_and_skips_paused_accounts(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $paid = User::factory()->create(['plan' => 'starter']);
        $free = User::factory()->create(['plan' => 'free']);
        $paused = User::factory()->create(['plan' => 'starter']);
        $paused->forceFill(['is_paused' => true])->save();
        $a = Domain::create(['user_id' => $paid->id, 'domain' => 'paid.example', 'region' => 'sa-east-1']);
        Domain::create(['user_id' => $free->id, 'domain' => 'free.example', 'region' => 'sa-east-1']);
        Domain::create(['user_id' => $paused->id, 'domain' => 'bad.example', 'region' => 'sa-east-1']);

        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson('/api/superadmin/regions/sa-east-1/move-domains', ['to' => 'ap-northeast-1', 'scope' => 'paid', 'dry_run' => true])
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.skipped.free_plan', 1)
            ->assertJsonPath('data.skipped.paused_or_suspended', 1);
        $this->assertSame([], $this->callsFor('create'));

        $this->postJson('/api/superadmin/regions/sa-east-1/move-domains', ['to' => 'ap-northeast-1', 'scope' => 'free', 'dry_run' => true])
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.skipped.paid_plan', 1);

        // The sync queue runs each job straight away.
        $this->postJson('/api/superadmin/regions/sa-east-1/move-domains', ['to' => 'ap-northeast-1', 'scope' => 'paid'])->assertStatus(202);

        $this->assertSame('ap-northeast-1', $a->fresh()->region);
        $this->assertSame('sa-east-1', Domain::where('domain', 'free.example')->value('region'));
        $this->assertSame('sa-east-1', Domain::where('domain', 'bad.example')->value('region'));
        $this->getJson('/api/superadmin/regions/sa-east-1/move-domains')->assertJsonPath('data.moved', 1)->assertJsonPath('data.total', 1);
        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\DomainRegionMoved::class, 1);
    }

    public function test_the_default_region_cannot_be_closed(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->patchJson('/api/superadmin/regions/ap-southeast-1', ['accepts_new_domains' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors('accepts_new_domains');
        $this->assertTrue(SesRegions::isEnabled('ap-southeast-1'));
    }

    public function test_custom_return_path_and_tracking_flags_are_applied_at_creation(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $data = $this->postJson('/api/domains', ['accept_policy' => true,
            'domain' => 'brand.example',
            'return_path' => 'bounce',
            'track_clicks' => true,
            'track_opens' => false,
        ])->assertCreated()->json('data');

        $this->assertSame('bounce.brand.example', $data['mail_from_domain']);
        $this->assertTrue($data['track_clicks']);
        $this->assertFalse($data['track_opens']);
        $this->assertSame(['mail_from', 'ap-southeast-1', 'brand.example', 'bounce.brand.example'], $this->callsFor('mail_from')[0]);
    }

    /**
     * The SES identity is account-wide. A second account adding a domain that
     * someone else already verified must not rewrite that owner's MAIL FROM
     * with its own return_path.
     */
    public function test_adding_a_domain_verified_by_another_account_leaves_its_mail_from_alone(): void
    {
        $owner = User::factory()->create();
        Domain::create([
            'user_id' => $owner->id,
            'domain' => 'victim.example',
            'region' => 'ap-southeast-1',
            'verification_status' => 'verified',
            'sending_enabled' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'victim.example', 'return_path' => 'evil'])->assertCreated();

        $this->assertSame([], $this->callsFor('mail_from'));
    }

    public function test_return_path_and_tracking_subdomain_must_be_single_labels_and_differ(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'a.example', 'return_path' => 'a.b'])->assertJsonValidationErrors('return_path');
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'a.example', 'tracking_subdomain' => '-x'])->assertJsonValidationErrors('tracking_subdomain');
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'a.example', 'return_path' => 'send', 'tracking_subdomain' => 'send'])->assertJsonValidationErrors('tracking_subdomain');
    }

    public function test_tracking_subdomain_gets_its_own_set_and_is_used_only_once_the_cname_resolves(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $data = $this->postJson('/api/domains', ['accept_policy' => true,
            'domain' => 'shop.example',
            'region' => 'ap-northeast-1',
            'tracking_subdomain' => 'links',
            'track_clicks' => true,
        ])->assertCreated()->json('data');

        $domain = Domain::find($data['id']);
        $set = 'sendscape-d-'.$domain->id;

        $this->assertSame($set, $domain->ses_config_set);
        $this->assertSame('pending', $data['tracking_status']);
        $this->assertSame(['tracking_domain', 'ap-northeast-1', $set, 'links.shop.example'], $this->callsFor('tracking_domain')[0]);
        $this->assertSame('arn:aws:sns:ap-northeast-1:123456789012:events', $this->callsFor('destination')[0][3]);
        $cname = collect($data['dns_records'])->firstWhere('name', 'links.shop.example');
        $this->assertSame('r.ap-northeast-1.awstrack.me', $cname['value']);

        $domain->forceFill(['verification_status' => 'verified', 'sending_enabled' => true])->save();
        $send = fn () => app(SendCore::class)->send($user->fresh(), ['from' => 'hi@shop.example', 'to' => ['a@b.example'], 'subject' => 'x', 'html' => '<p>x</p>'], 'api');

        // CNAME not there yet: the region's shared set, not the domain's.
        $send();
        $this->assertSame(['send', 'ap-northeast-1', 'user-'.$user->id, 'sendscape-v1'], last($this->callsFor('send')));

        $this->cnames = ['r.ap-northeast-1.awstrack.me'];
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk()->assertJsonPath('data.tracking_status', 'verified');

        $send();
        $this->assertSame(['send', 'ap-northeast-1', 'user-'.$user->id, $set], last($this->callsFor('send')));

        $this->deleteJson("/api/domains/{$domain->id}")->assertOk();
        $this->assertSame(['delete_set', 'ap-northeast-1', $set], $this->callsFor('delete_set')[0]);
        $this->assertSame('ap-northeast-1', $this->callsFor('delete')[0][1]);
    }

    public function test_sends_use_the_domains_region_and_its_own_breaker(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'br.example', 'region' => 'sa-east-1'])->json('data.id');
        Domain::find($id)->forceFill(['verification_status' => 'verified', 'sending_enabled' => true])->save();

        // The default region's breaker says nothing about Sao Paulo.
        Cache::put(SendCore::SET_BREAKER_KEY, 'tripped', 60);
        app(SendCore::class)->send($user->fresh(), ['from' => 'hi@br.example', 'to' => ['a@b.example'], 'subject' => 'x', 'html' => '<p>x</p>'], 'api');
        $this->assertSame(['send', 'sa-east-1', 'user-'.$user->id, 'sendscape-v1'], last($this->callsFor('send')));

        Cache::put(SendCore::setBreakerKey('sa-east-1'), 'tripped', 60);
        app(SendCore::class)->send($user->fresh(), ['from' => 'hi@br.example', 'to' => ['a@b.example'], 'subject' => 'x', 'html' => '<p>x</p>'], 'api');
        $this->assertSame(['send', 'sa-east-1', 'user-'.$user->id, null], last($this->callsFor('send')));
    }

    public function test_removing_a_suppression_clears_it_in_every_region_the_user_has_a_tenant_in(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['domain_limit' => 5])->save();
        Sanctum::actingAs($user);
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'sg.example'])->assertCreated();
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'jp.example', 'region' => 'ap-northeast-1'])->assertCreated();

        $suppression = $user->suppressions()->create(['address' => 'x@y.example', 'reason' => 'bounce']);
        $this->deleteJson("/api/suppressions/{$suppression->id}")->assertOk();

        $this->assertEqualsCanonicalizing(
            [['unsuppress', 'ap-southeast-1', 'x@y.example', 'user-'.$user->id], ['unsuppress', 'ap-northeast-1', 'x@y.example', 'user-'.$user->id]],
            $this->callsFor('unsuppress'),
        );
    }

    public function test_sns_accepts_every_regional_topic(): void
    {
        $this->assertEqualsCanonicalizing([
            'arn:aws:sns:ap-southeast-1:123456789012:events',
            'arn:aws:sns:ap-northeast-1:123456789012:events',
            'arn:aws:sns:sa-east-1:123456789012:events',
        ], SesRegions::topicArns());
    }
}
