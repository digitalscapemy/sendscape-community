<?php

namespace Tests\Feature;

use App\Mail\PoliciesUpdated;
use App\Models\Domain;
use App\Models\PolicyAcceptance;
use App\Models\PolicyAnnouncement;
use App\Models\User;
use App\Services\SesClient;
use App\Support\Policies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The evidence trail: a customer cannot sign up or add a domain without
 * ticking the box, every tick is recorded with the version, IP and context,
 * and a policy change can be announced to everyone exactly once.
 */
class PolicyAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function createDomainIdentity(string $domain): array
            {
                return ['tokens' => ['t1', 't2', 't3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function deleteEmailIdentity(string $domain): void {}
        });
    }

    private function register(array $over = []): TestResponse
    {
        return $this->postJson('/api/auth/register', $over + [
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'password' => 'password1234',
        ]);
    }

    public function test_registering_without_accepting_the_terms_is_refused(): void
    {
        $this->register()->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->register(['accept_terms' => false])->assertStatus(422)->assertJsonValidationErrors('accept_terms');

        $this->assertSame(0, User::count());
    }

    public function test_registering_records_terms_and_aup_with_version_ip_and_context(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->register(['accept_terms' => true])->assertCreated();

        $user = User::firstOrFail();
        $rows = PolicyAcceptance::where('user_id', $user->id)->get();

        $this->assertEqualsCanonicalizing(Policies::requiredFor('register'), $rows->pluck('policy')->all());
        foreach ($rows as $row) {
            $this->assertSame('register', $row->context);
            $this->assertSame(Policies::version($row->policy), $row->version);
            $this->assertSame('203.0.113.9', $row->ip);
            $this->assertSame($user->id, $row->actor_user_id);
            $this->assertSame(hash('sha256', 'ali@example.com'), $row->email_hash);
        }
    }

    public function test_adding_a_domain_requires_accepting_the_sending_rules(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['domain' => 'acme.test'])
            ->assertStatus(422)->assertJsonValidationErrors('accept_policy');

        $this->assertSame(0, Domain::count());
        $this->assertSame(0, PolicyAcceptance::count());
    }

    public function test_adding_a_domain_records_each_required_policy_against_that_domain(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['domain' => 'acme.test', 'accept_policy' => true])->assertCreated();

        $rows = PolicyAcceptance::where('user_id', $user->id)->where('context', 'domain_add')->get();
        $this->assertEqualsCanonicalizing(Policies::requiredFor('domain_add'), $rows->pluck('policy')->all());
        $this->assertSame(['acme.test'], $rows->pluck('domain')->unique()->values()->all());
    }

    public function test_a_paused_account_cannot_add_a_domain_and_no_acceptance_is_written(): void
    {
        $user = User::factory()->create();
        $user->forceFill(User::pauseAttributes('Test pause', 'manual'))->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/domains', ['domain' => 'fresh.test', 'accept_policy' => true])
            ->assertStatus(403)->assertJsonPath('error', 'account_paused');

        $this->assertSame(0, Domain::count());
        $this->assertSame(0, PolicyAcceptance::where('context', 'domain_add')->count());
    }

    public function test_an_operator_can_still_add_a_domain_for_a_paused_account_recorded_as_operator(): void
    {
        $user = User::factory()->create();
        $user->forceFill(User::pauseAttributes('Test pause', 'manual'))->save();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/domains", ['domain' => 'ops.test'])->assertCreated();

        $this->assertSame(['operator'], PolicyAcceptance::where('user_id', $user->id)->pluck('context')->unique()->values()->all());
    }

    public function test_the_customer_can_read_their_own_acceptance_history(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->postJson('/api/domains', ['domain' => 'acme.test', 'accept_policy' => true])->assertCreated();

        $this->getJson('/api/policy-acceptances')
            ->assertOk()
            ->assertJsonCount(count(Policies::requiredFor('domain_add')), 'data')
            ->assertJsonPath('data.0.domain', 'acme.test');
    }

    public function test_the_public_policies_endpoint_serves_versions_and_live_thresholds(): void
    {
        $this->getJson('/api/policies')
            ->assertOk()
            ->assertJsonPath('thresholds.bounce_rate.limit', 0.04)
            ->assertJsonPath('thresholds.complaint_rate.limit', 0.0008)
            ->assertJsonPath('thresholds.bounce_rate.pause_limit', 0.05)
            ->assertJsonPath('thresholds.complaint_rate.pause_limit', 0.001)
            ->assertJsonPath('thresholds.pause_min_volume', 1000)
            ->assertJsonFragment(['key' => 'aup', 'version' => Policies::version('aup')]);
    }

    public function test_announcing_a_policy_emails_every_live_account_once(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $suspended = User::factory()->create();
        $suspended->forceFill(['suspended_at' => now(), 'suspended_reason' => 'x'])->save();
        $purged = User::factory()->create();
        $purged->forceFill(['purged_at' => now()])->save();
        Mail::fake(); // drop the suspension notice queued above

        $this->artisan('policy:announce', ['policies' => ['aup'], '--summary' => 'Clearer rules on lists.'])->assertSuccessful();

        Mail::assertQueued(PoliciesUpdated::class, 3);
        Mail::assertQueued(PoliciesUpdated::class, fn ($m) => $m->hasTo($suspended->email));
        Mail::assertNotQueued(PoliciesUpdated::class, fn ($m) => $m->hasTo($purged->email));

        // Re-running the same version reaches nobody new.
        $this->artisan('policy:announce', ['policies' => ['aup'], '--summary' => 'Clearer rules on lists.'])->assertSuccessful();
        Mail::assertQueued(PoliciesUpdated::class, 3);

        $ann = PolicyAnnouncement::firstOrFail();
        $this->assertSame(3, $ann->recipients);
        $this->assertNotNull($ann->sent_at);
        $this->assertNotNull($a->id + $b->id);
    }

    public function test_a_dry_run_sends_nothing(): void
    {
        User::factory()->count(2)->create();

        $this->artisan('policy:announce', ['policies' => ['terms'], '--dry-run' => true])->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(0, PolicyAnnouncement::count());
    }

    public function test_superadmin_announces_from_the_panel_and_customers_cannot(): void
    {
        User::factory()->create();
        $customer = User::factory()->create();

        Sanctum::actingAs($customer);
        $this->postJson('/api/superadmin/policies/announce', ['policy' => 'aup', 'summary' => 'Something changed.'])->assertForbidden();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson('/api/superadmin/policies')->assertOk()->assertJsonPath('recipient_count', 3);
        $this->postJson('/api/superadmin/policies/announce', ['policy' => 'aup', 'summary' => 'Something changed.'])
            ->assertOk()->assertJsonPath('data.queued', 3);
    }
}
