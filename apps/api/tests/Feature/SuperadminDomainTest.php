<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminDomainTest extends TestCase
{
    use RefreshDatabase;

    public array $sesCalls = [];

    public bool $sesVerified = true;

    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sesCalls = [];
        $this->app->instance(SesClient::class, $this->fakeSes());

        $this->customer = User::factory()->create(['domain_limit' => 1]);
        // The creating hook copies the free plan's limits; pin the cap for these tests.
        $this->customer->forceFill(['domain_limit' => 1])->save();
        Sanctum::actingAs(User::factory()->superadmin()->create());
    }

    protected function fakeSes(): SesClient
    {
        $test = $this;

        return new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function createDomainIdentity(string $domain): array
            {
                $this->test->sesCalls[] = ['create', $domain];

                return ['tokens' => ['tok1', 'tok2', 'tok3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void
            {
                $this->test->sesCalls[] = ['mail_from', $domain];
            }

            public function getIdentity(string $domain): array
            {
                return [
                    'verified' => $this->test->sesVerified,
                    'dkim_status' => $this->test->sesVerified ? 'SUCCESS' : 'PENDING',
                    'tokens' => ['tok1', 'tok2', 'tok3'],
                    'mail_from_domain' => 'send.'.$domain,
                    'mail_from_status' => 'SUCCESS',
                ];
            }

            public function deleteEmailIdentity(string $domain): void
            {
                $this->test->sesCalls[] = ['delete', $domain];
            }
        };
    }

    protected function domainFor(User $user, string $name, string $status = 'pending'): Domain
    {
        return Domain::create([
            'user_id' => $user->id,
            'domain' => $name,
            'verification_status' => $status,
            'dkim_status' => $status === 'verified' ? 'success' : 'pending',
            'sending_enabled' => $status === 'verified',
        ]);
    }

    public function test_admin_adds_a_domain_for_the_customer_and_gets_dns_records(): void
    {
        $this->postJson("/api/superadmin/users/{$this->customer->id}/domains", ['domain' => 'Acme.MY'])
            ->assertCreated()
            ->assertJsonPath('data.domain', 'acme.my')
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonStructure(['data' => ['dns_records']]);

        $this->assertContains(['create', 'acme.my'], $this->sesCalls);
        $this->assertSame(1, $this->customer->domains()->count());
        $this->assertDatabaseHas('security_events', ['event' => 'admin.domain_added', 'user_id' => $this->customer->id]);
    }

    public function test_the_plan_cap_applies_unless_the_operator_overrides_it(): void
    {
        $this->domainFor($this->customer, 'first.my');

        $this->postJson("/api/superadmin/users/{$this->customer->id}/domains", ['domain' => 'second.my'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_limit_reached');

        $this->postJson("/api/superadmin/users/{$this->customer->id}/domains", ['domain' => 'second.my', 'ignore_limit' => true])
            ->assertCreated();

        $this->assertSame(2, $this->customer->domains()->count());
    }

    public function test_duplicate_is_refused(): void
    {
        $this->domainFor($this->customer, 'acme.my');

        $this->postJson("/api/superadmin/users/{$this->customer->id}/domains", ['domain' => 'acme.my', 'ignore_limit' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'duplicate');
    }

    public function test_verify_flips_the_status(): void
    {
        $domain = $this->domainFor($this->customer, 'acme.my');

        $this->postJson("/api/superadmin/users/{$this->customer->id}/domains/{$domain->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.sending_enabled', true);
    }

    public function test_verify_keeps_the_claimed_by_another_account_guard(): void
    {
        $this->domainFor(User::factory()->create(), 'acme.my', 'verified');
        $domain = $this->domainFor($this->customer, 'acme.my');

        $this->postJson("/api/superadmin/users/{$this->customer->id}/domains/{$domain->id}/verify")
            ->assertStatus(409)
            ->assertJsonPath('error', 'domain_claimed');

        $this->assertSame('pending', $domain->fresh()->verification_status);
    }

    public function test_tracking_toggles(): void
    {
        $domain = $this->domainFor($this->customer, 'acme.my');

        $this->patchJson("/api/superadmin/users/{$this->customer->id}/domains/{$domain->id}", ['track_opens' => true])
            ->assertOk()
            ->assertJsonPath('data.track_opens', true)
            ->assertJsonPath('data.track_clicks', false);
    }

    public function test_delete_tears_down_and_soft_deletes(): void
    {
        $domain = $this->domainFor($this->customer, 'acme.my', 'verified');

        $this->deleteJson("/api/superadmin/users/{$this->customer->id}/domains/{$domain->id}")->assertOk();

        $this->assertContains(['delete', 'acme.my'], $this->sesCalls);
        $this->assertSoftDeleted('domains', ['id' => $domain->id]);
        $this->assertDatabaseHas('security_events', ['event' => 'admin.domain_removed', 'user_id' => $this->customer->id]);
    }

    public function test_a_domain_of_another_user_is_404_under_this_user(): void
    {
        $foreign = $this->domainFor(User::factory()->create(), 'other.my');

        $this->deleteJson("/api/superadmin/users/{$this->customer->id}/domains/{$foreign->id}")->assertNotFound();
        $this->patchJson("/api/superadmin/users/{$this->customer->id}/domains/{$foreign->id}", ['track_opens' => true])->assertNotFound();

        $this->assertNotSoftDeleted('domains', ['id' => $foreign->id]);
    }

    protected function transfer(Domain $domain, array $body)
    {
        return $this->postJson("/api/superadmin/users/{$this->customer->id}/domains/{$domain->id}/transfer", $body);
    }

    public function test_transfer_moves_a_verified_domain_to_another_account(): void
    {
        $target = User::factory()->create(['domain_limit' => 1, 'email' => 'new@owner.my']);
        $domain = $this->domainFor($this->customer, 'acme.my', 'verified');

        $this->transfer($domain, ['email' => 'NEW@owner.my'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.owner_email', 'new@owner.my');

        $domain->refresh();
        $this->assertSame($target->id, $domain->user_id);
        $this->assertTrue($domain->sending_enabled);
        $this->assertNotContains(['delete', 'acme.my'], $this->sesCalls);
        $this->assertDatabaseHas('security_events', ['event' => 'admin.domain_transferred_out', 'user_id' => $this->customer->id]);
        $this->assertDatabaseHas('security_events', ['event' => 'admin.domain_transferred_in', 'user_id' => $target->id]);
    }

    public function test_transfer_respects_the_targets_plan_cap_unless_overridden(): void
    {
        $target = User::factory()->create(['domain_limit' => 1]);
        $target->forceFill(['domain_limit' => 1])->save();
        $this->domainFor($target, 'theirs.my');
        $domain = $this->domainFor($this->customer, 'acme.my');

        $this->transfer($domain, ['email' => $target->email])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_limit_reached');

        $this->transfer($domain, ['email' => $target->email, 'ignore_limit' => true])->assertOk();
        $this->assertSame($target->id, $domain->fresh()->user_id);
    }

    public function test_transfer_refuses_unknown_same_and_duplicate_targets(): void
    {
        $domain = $this->domainFor($this->customer, 'acme.my');
        $target = User::factory()->create(['domain_limit' => 5]);
        $this->domainFor($target, 'acme.my');

        $this->transfer($domain, ['email' => 'nobody@nowhere.my'])->assertStatus(422)->assertJsonPath('error', 'not_found');
        $this->transfer($domain, ['email' => $this->customer->email])->assertStatus(422)->assertJsonPath('error', 'same_owner');
        $this->transfer($domain, ['email' => $target->email])->assertStatus(422)->assertJsonPath('error', 'duplicate');

        $this->assertSame($this->customer->id, $domain->fresh()->user_id);
    }

    public function test_transfer_is_refused_while_a_broadcast_is_in_flight(): void
    {
        $target = User::factory()->create(['domain_limit' => 5]);
        $domain = $this->domainFor($this->customer, 'acme.my', 'verified');
        Broadcast::forceCreate([
            'user_id' => $this->customer->id,
            'domain_id' => $domain->id,
            'status' => 'scheduled',
            'from_address' => 'hi@acme.my',
            'subject' => 'Hello',
        ]);

        $this->transfer($domain, ['email' => $target->email])
            ->assertStatus(409)
            ->assertJsonPath('error', 'broadcast_in_flight');

        $this->assertSame($this->customer->id, $domain->fresh()->user_id);
    }

    public function test_transfer_replaces_the_targets_soft_deleted_row_without_widening_its_keys(): void
    {
        $target = User::factory()->create(['domain_limit' => 5]);
        $old = $this->domainFor($target, 'acme.my');
        $old->delete();
        $deadKey = ApiKey::forceCreate([
            'user_id' => $target->id, 'name' => 'old', 'prefix' => 'ss_x', 'hash' => 'h', 'domain_id' => $old->id,
        ]);
        $domain = $this->domainFor($this->customer, 'acme.my', 'verified');

        $this->transfer($domain, ['email' => $target->email])->assertOk();

        $this->assertDatabaseMissing('domains', ['id' => $old->id]);
        $this->assertDatabaseMissing('api_keys', ['id' => $deadKey->id]);
        $this->assertSame($target->id, $domain->fresh()->user_id);
    }

    public function test_list_returns_only_this_users_domains(): void
    {
        $this->domainFor($this->customer, 'mine.my');
        $this->domainFor(User::factory()->create(), 'theirs.my');

        $this->getJson("/api/superadmin/users/{$this->customer->id}/domains")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.domain', 'mine.my');
    }
}
