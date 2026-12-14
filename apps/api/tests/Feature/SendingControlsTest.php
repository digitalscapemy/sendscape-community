<?php

namespace Tests\Feature;

use App\Contracts\QuotaPolicy;
use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\SesClient;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Resend + Mailgun sending controls (2026-12-05): the custom sending limit,
 * domain disable, the usage API, quota headers and deliverability insights.
 */
class SendingControlsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Domain $domain;

    protected string $key;

    public array $txt = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public int $calls = 0;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                return 'fake-'.(++$this->calls);
            }

            public function suppress(string $address, string $reason, ?string $tenantName = null): bool
            {
                return true;
            }
        });

        $test = $this;
        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(protected $test) {}

            public function txt(string $host): array
            {
                return $this->test->txt[$host] ?? [];
            }
        });

        $this->user = User::factory()->create(['daily_limit' => 5000, 'monthly_limit' => 50000]);
        $this->domain = Domain::create([
            'user_id' => $this->user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
        Sanctum::actingAs($this->user);
        $this->key = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        $this->app['auth']->forgetGuards();
    }

    protected function send(array $over = []): TestResponse
    {
        return $this->withHeader('Authorization', "Bearer {$this->key}")->postJson('/v1/emails', $over + [
            'from' => 'hello@example.com',
            'to' => 'person@gmail.com',
            'subject' => 'Hi',
            'html' => '<p>Hello</p>',
        ]);
    }

    public function test_new_accounts_send_at_their_plan_limits_straight_away(): void
    {
        // Resend's model: no probation, no verification form, no warm-up.
        $this->send(['to' => array_map(fn ($i) => "p{$i}@gmail.com", range(1, 20))])->assertStatus(202);
        $this->send()->assertStatus(202);
    }

    // --- Custom sending limit (Mailgun) --------------------------------------

    public function test_custom_limit_stops_sending_and_reenable_lets_it_continue(): void
    {
        Sanctum::actingAs($this->user);
        $this->putJson('/api/sending-controls/custom-limit', ['limit' => 2])->assertOk()->assertJsonPath('data.custom_limit.limit', 2);
        $this->app['auth']->forgetGuards();

        $this->send()->assertStatus(202);
        $this->send()->assertStatus(202);
        $this->send()->assertStatus(429)->assertJsonPath('error', 'custom_limit_reached');
        $this->assertNotNull($this->user->fresh()->custom_limit_reached_at);

        $this->withHeader('Authorization', "Bearer {$this->key}")->getJson('/v1/account/limit/custom')
            ->assertOk()->assertJsonPath('disabled', true);
        // Re-enabling is the signed-in owner's call: a leaked key must not
        // be able to lift the guard set against it.
        $this->withHeader('Authorization', "Bearer {$this->key}")->putJson('/v1/account/limit/custom/enable')
            ->assertStatus(403)->assertJsonPath('error', 'custom_limit_dashboard_only');
        $this->send()->assertStatus(429);

        Sanctum::actingAs($this->user);
        $this->postJson('/api/sending-controls/custom-limit/enable')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->send()->assertStatus(202);
    }

    public function test_custom_limit_can_be_set_over_the_api_but_only_cleared_in_the_dashboard(): void
    {
        $auth = fn () => $this->withHeader('Authorization', "Bearer {$this->key}");
        $auth()->putJson('/v1/account/limit/custom', ['limit' => 1])->assertOk()->assertJsonPath('limit', 1);
        $this->send()->assertStatus(202);
        $this->send()->assertStatus(429);
        $auth()->putJson('/v1/account/limit/custom', ['limit' => null])->assertStatus(403);
        $this->send()->assertStatus(429);

        Sanctum::actingAs($this->user);
        $this->putJson('/api/sending-controls/custom-limit', ['limit' => null])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->send()->assertStatus(202);
    }

    // --- Overage cap (Resend) ------------------------------------------------

    public function test_overage_stops_at_the_cap_percent(): void
    {
        $this->user->forceFill([
            'plan' => 'starter', 'monthly_limit' => 1000, 'allow_email_overage' => true,
            'overage_cap_percent' => 100, 'wallet_balance_cents' => 100000,
        ])->save();

        if (app(QuotaPolicy::class)->overageBlockPrice($this->user->fresh()) === null) {
            $this->markTestSkipped('This edition sells no overage.');
        }

        QuotaCounter::where('user_id', $this->user->id)->delete();
        // At the monthly limit: one block (1,000 = 100%) may be bought, a second may not.
        QuotaCounter::reserve($this->user->fresh(), 5000, 1000, 1000);
        QuotaCounter::reserve($this->user->fresh(), 5000, 1000, 1000);
        $this->assertSame(1000, QuotaCounter::currentMonthExtra($this->user));

        $this->expectException(SendRejected::class);
        QuotaCounter::reserve($this->user->fresh(), 5000, 1000, 1);
    }

    // --- Domain disable (Mailgun) --------------------------------------------

    protected function bounceFromDomain(int $sent, int $bounced): void
    {
        for ($i = 0; $i < $sent; $i++) {
            SendLog::create([
                'user_id' => $this->user->id, 'domain_id' => $this->domain->id, 'ses_message_id' => "m{$i}",
                'from_address' => 'hello@example.com', 'to_address' => "r{$i}@gmail.com", 'channel' => 'api', 'status' => 'accepted',
            ]);
        }
        for ($i = 0; $i < $bounced; $i++) {
            app(SuppressionService::class)->record("r{$i}@gmail.com", 'bounce', "m{$i}", '550 no such user', ['type' => 'Permanent', 'subtype' => 'General']);
        }
    }

    public function test_a_domain_over_its_bounce_rate_is_disabled_on_its_own(): void
    {
        config(['sending.domain_disable.min_bounces' => 5]);
        $this->bounceFromDomain(100, 6);

        $domain = $this->domain->fresh();
        $this->assertTrue($domain->isDisabled());
        $this->send()->assertStatus(403)->assertJsonPath('error', 'domain_disabled');

        Sanctum::actingAs($this->user);
        $this->getJson("/api/domains/{$domain->id}")->assertOk()->assertJsonPath('data.disabled.reason', $domain->disabled_reason);

        Sanctum::actingAs(User::factory()->create(['is_superadmin' => true]));
        $this->postJson("/api/superadmin/users/{$this->user->id}/domains/{$domain->id}/enable")->assertOk()->assertJsonPath('data.disabled', null);
        $this->app['auth']->forgetGuards();
        $this->send()->assertStatus(202);
    }

    public function test_a_domain_under_the_floors_is_not_disabled(): void
    {
        $this->bounceFromDomain(100, 4);
        $this->assertFalse($this->domain->fresh()->isDisabled());
    }

    // --- Usage API + headers (Resend) ----------------------------------------

    public function test_usage_api_reports_quotas_and_limits(): void
    {
        $this->send()->assertStatus(202);

        $this->withHeader('Authorization', "Bearer {$this->key}")->getJson('/v1/usage')
            ->assertOk()
            ->assertJsonPath('emails.daily.used', 1)
            ->assertJsonPath('emails.monthly.used', 1)
            ->assertJsonPath('emails.daily.limit', $this->user->fresh()->effectiveDailyLimit())
            ->assertJsonPath('pay_as_you_go.cap_percent', 400)
            ->assertJsonPath('domains.used', 1)
            ->assertJsonStructure(['emails' => ['daily' => ['resets_at'], 'monthly' => ['resets_at', 'extra']], 'custom_limit', 'contacts', 'rate_limit']);
    }

    public function test_send_responses_carry_quota_and_ratelimit_headers(): void
    {
        $this->send()->assertStatus(202)
            ->assertHeader('X-Sendscape-Daily-Quota', '1')
            ->assertHeader('X-Sendscape-Monthly-Quota', '1')
            ->assertHeader('ratelimit-limit', '600')
            ->assertHeader('ratelimit-remaining');
    }

    // --- Deliverability insights (Resend) ------------------------------------

    public function test_insights_flag_what_needs_attention(): void
    {
        $id = $this->send([
            'from' => 'no-reply@example.com',
            'html' => '<a href="https://other-site.net/x">x</a> <a href="https://youtu.be/abc">v</a> <a href="https://www.example.com/y">y</a>',
        ])->assertStatus(202)->json('id');

        Sanctum::actingAs($this->user);
        $checks = collect($this->getJson("/api/send-logs/{$id}/insights")->assertOk()->json('data.attention'))->keyBy('key');

        $this->assertFalse($checks['link_domains']['pass']);
        $this->assertStringContainsString('other-site.net', $checks['link_domains']['detail']);
        $this->assertStringNotContainsString('www.example.com', $checks['link_domains']['detail']);
        $this->assertFalse($checks['dmarc']['pass']);
        $this->assertFalse($checks['plain_text']['pass']);
        $this->assertFalse($checks['no_reply']['pass']);
        $this->assertTrue($checks['body_size']['pass']);
        $this->assertFalse($checks['youtube_links']['pass']);
    }

    public function test_insights_pass_a_clean_message(): void
    {
        $this->txt['_dmarc.example.com'] = ['v=DMARC1; p=none;'];
        $id = $this->send([
            'from' => 'hello@updates.example.com',
            'html' => '<a href="https://example.com/a">a</a>',
            'text' => 'Hello',
        ])->assertStatus(202)->json('id');

        Sanctum::actingAs($this->user);
        $data = $this->getJson("/api/send-logs/{$id}/insights")->assertOk()->json('data');

        $this->assertTrue($data['available']);
        foreach ($data['attention'] as $check) {
            $this->assertTrue($check['pass'], $check['key']);
        }
        $this->assertTrue(collect($data['improvements'])->firstWhere('key', 'subdomain')['pass']);
    }

    public function test_insights_are_scoped_to_the_account(): void
    {
        $id = $this->send()->assertStatus(202)->json('id');
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/send-logs/{$id}/insights")->assertNotFound();
    }
}
