<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\ContactSegment;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\SendLogEvent;
use App\Models\SmtpCredential;
use App\Models\Suppression;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\AccountPurger;
use App\Services\SesClient;
use App\Support\AccountHooks;
use App\Support\BaseAccountHook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    public array $sesCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sesCalls = [];
        $this->app->instance(SesClient::class, $this->fakeSes());
    }

    /** Records which SES calls fire, so teardown can be asserted. */
    protected function fakeSes(): SesClient
    {
        $test = $this;

        return new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function deleteEmailIdentity(string $domain): void
            {
                $this->test->sesCalls[] = ['delete', $domain];
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void
            {
                $this->test->sesCalls[] = ['dissociate', $tenantName, $domain];
            }
        };
    }

    protected function googleOnlyUser(): User
    {
        return User::factory()->create(['password' => null, 'google_id' => 'g-123']);
    }

    /**
     * Have an edition hook claim the account must outlive its deletion (Cloud:
     * invoices, affiliate payouts), so the purge takes the tombstone branch.
     */
    protected function keepTombstone(User $user): void
    {
        $this->app->instance('test.keeps-tombstone', new class($user->id) extends BaseAccountHook
        {
            public function __construct(public int $userId) {}

            public function keepsTombstone(User $user): bool
            {
                return $user->id === $this->userId;
            }
        });
        $this->app->tag(['test.keeps-tombstone'], AccountHooks::TAG);
    }

    public function test_guest_gets_401(): void
    {
        $this->deleteJson('/api/settings/account', ['confirmation' => 'x@y.com'])->assertStatus(401);
    }

    public function test_wrong_confirmation_leaves_account_intact(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'someone@else.com',
            'current_password' => 'secret123',
        ])->assertStatus(422);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'me@example.com']);
    }

    public function test_confirmation_is_case_insensitive(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/account', [
            'confirmation' => '  ME@EXAMPLE.COM  ',
            'current_password' => 'secret123',
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_wrong_password_leaves_account_intact(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'wrong-pass',
        ])->assertStatus(422);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_password_is_required_when_the_account_has_one(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/account', ['confirmation' => 'me@example.com'])
            ->assertStatus(422);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_google_only_account_deletes_without_a_password(): void
    {
        $user = $this->googleOnlyUser();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/account', ['confirmation' => $user->email])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_paused_account_cannot_delete_itself(): void
    {
        $user = User::factory()->create(['email' => 'paused@example.com']);
        $user->forceFill(['is_paused' => true])->save();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'paused@example.com',
            'current_password' => 'password',
        ])->assertStatus(403);

        $this->assertNotNull(User::find($user->id));
        $this->assertNull(User::find($user->id)->purged_at);
    }

    public function test_tombstone_purge_deletes_the_marketing_audience(): void
    {
        $user = User::factory()->create(['email' => 'sender@example.com']);
        $this->keepTombstone($user);

        $contact = Contact::create(['user_id' => $user->id, 'email' => 'reader@example.com', 'first_name' => 'R']);
        $group = ContactGroup::create(['user_id' => $user->id, 'name' => 'VIP']);
        DB::table('contact_group_members')->insert(['contact_group_id' => $group->id, 'contact_id' => $contact->id]);
        $segment = ContactSegment::create(['user_id' => $user->id, 'name' => 'Readers', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'subscribed', 'op' => 'is_subscribed']]]]);
        $broadcast = Broadcast::create([
            'user_id' => $user->id, 'status' => 'sent', 'from_address' => 'news@example.com', 'subject' => 'Hi',
            'audience_type' => 'segment', 'segment_id' => $segment->id,
        ]);
        BroadcastRecipient::create(['broadcast_id' => $broadcast->id, 'contact_id' => $contact->id, 'email' => $contact->email, 'status' => 'sent']);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'sender@example.com',
            'current_password' => 'password',
        ])->assertOk();

        // The row survives as a tombstone (a hook keeps it) ...
        $this->assertNotNull(User::find($user->id)->purged_at);
        // ... but nothing of the audience does.
        $this->assertSame(0, Contact::where('user_id', $user->id)->count());
        $this->assertSame(0, ContactGroup::where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('contact_group_members')->count());
        $this->assertSame(0, Broadcast::where('user_id', $user->id)->count());
        $this->assertSame(0, BroadcastRecipient::count());
        $this->assertSame(0, ContactSegment::where('user_id', $user->id)->count());
    }

    public function test_tombstone_purge_deletes_the_send_log_timeline(): void
    {
        $user = User::factory()->create(['email' => 'timeline@example.com']);
        $this->keepTombstone($user);
        $log = $user->sendLogs()->create(['from_address' => 'hi@example.com', 'to_address' => 'a@dest.com', 'status' => 'delivered']);
        SendLogEvent::record($log, 'delivered', 'x');
        $this->assertSame(1, SendLogEvent::where('user_id', $user->id)->count());

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'timeline@example.com',
            'current_password' => 'password',
        ])->assertOk();

        $this->assertNotNull(User::find($user->id)->purged_at);
        $this->assertSame(0, SendLogEvent::where('user_id', $user->id)->count());
    }

    public function test_tombstone_purge_deletes_webhook_endpoints_and_deliveries(): void
    {
        $user = User::factory()->create(['email' => 'hooks@example.com']);
        $this->keepTombstone($user);
        [$endpoint] = WebhookEndpoint::mint($user, 'https://example.com/hooks', ['email.sent']);
        WebhookDelivery::insertOrIgnore([
            'endpoint_id' => $endpoint->id, 'event' => 'email.sent', 'event_id' => 'evt1', 'payload' => '{}',
            'status' => 'pending', 'created_at' => now(),
        ]);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'hooks@example.com',
            'current_password' => 'password',
        ])->assertOk();

        $this->assertNotNull(User::find($user->id)->purged_at);
        $this->assertSame(0, WebhookEndpoint::count());
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_superadmin_cannot_delete_themselves(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        $user->forceFill(['is_superadmin' => true])->save();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/account', [
            'confirmation' => $user->email,
            'current_password' => 'secret123',
        ])->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_account_without_payments_is_deleted_outright(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'acme-shop.com',
            'verification_status' => 'verified',
            'ses_tenant_at' => now(),
        ]);
        [$key] = ApiKey::mint($user, 'prod');
        SmtpCredential::create([
            'user_id' => $user->id,
            'label' => 'relay',
            'username' => 'ss_'.Str::random(16),
            'password_hash' => 'hashed',
        ]);
        SendLog::create([
            'user_id' => $user->id,
            'domain_id' => $domain->id,
            'from_address' => 'hi@acme-shop.com',
            'to_address' => 'dest@x.com',
            'subject' => 'Hi',
            'channel' => 'api',
            'status' => 'accepted',
        ]);
        QuotaCounter::create([
            'user_id' => $user->id,
            'period' => 'day',
            'period_key' => '2026-08-02',
            'count' => 5,
        ]);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertSame(0, Domain::withTrashed()->where('user_id', $user->id)->count());
        $this->assertDatabaseMissing('api_keys', ['id' => $key->id]);
        $this->assertDatabaseMissing('smtp_credentials', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('send_logs', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('quota_counters', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);

        // The SES identity is released so another account can verify it.
        $this->assertContains(['delete', 'acme-shop.com'], $this->sesCalls);
        $this->assertContains(['dissociate', "user-{$user->id}", 'acme-shop.com'], $this->sesCalls);
    }

    public function test_a_kept_account_becomes_a_scrubbed_tombstone(): void
    {
        $user = User::factory()->create([
            'name' => 'Real Name',
            'email' => 'me@example.com',
            'password' => 'secret123',
            'avatar' => 'data:image/png;base64,AAA',
            'google_id' => 'g-999',
        ]);
        $this->keepTombstone($user);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        // The row survives (an edition hook keeps it, e.g. for invoices)...
        $user->refresh();
        $this->assertNotNull($user->purged_at);
        $this->assertSame('Deleted user', $user->name);
        $this->assertSame("deleted-{$user->id}@deleted.invalid", $user->email);
        $this->assertNull($user->password);
        $this->assertNull($user->google_id);
        $this->assertNull($user->avatar);

    }

    public function test_a_tombstone_keeps_no_ip_fingerprint_or_two_factor_secret(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        $user->forceFill([
            'signup_ip' => '203.0.113.7',
            'signup_visitor' => str_repeat('f', 32),
            'signup_attribution' => ['first' => ['referrer' => 'https://example.org/post']],
            'last_login_ip' => '203.0.113.8',
            'newsletter_consent_ip' => '203.0.113.9',
            'email_verification_code' => 'code-hash',
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['aaaa-bbbb'],
            'two_factor_confirmed_at' => now(),
            'two_factor_last_timestep' => 123,
            'country' => 'US',
        ])->save();
        $this->keepTombstone($user);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        $row = DB::table('users')->where('id', $user->id)->first();
        $this->assertNotNull($row->purged_at);
        foreach (['signup_ip', 'signup_visitor', 'signup_attribution', 'last_login_ip', 'newsletter_consent_ip',
            'email_verification_code', 'two_factor_secret', 'two_factor_recovery_codes',
            'two_factor_confirmed_at', 'two_factor_last_timestep'] as $column) {
            $this->assertNull($row->{$column}, "{$column} survived the purge");
        }
        // Billing country stays: invoices on the tombstone are kept for tax.
        $this->assertSame('US', $row->country);
    }

    public function test_purge_revokes_dashboard_tokens_and_web_sessions(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        $user->createToken('other-browser');
        DB::table('sessions')->insert([
            'id' => 'sess-1', 'user_id' => $user->id, 'ip_address' => '203.0.113.1',
            'user_agent' => 'x', 'payload' => '', 'last_activity' => time(),
        ]);
        $this->keepTombstone($user);

        app(AccountPurger::class)->purge($user);

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_purged_email_is_freed_and_tombstone_cannot_log_in(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        $this->keepTombstone($user);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        // The old credentials are dead...
        $this->postJson('/api/auth/login', [
            'email' => 'me@example.com',
            'password' => 'secret123',
        ])->assertStatus(422);

        // ...and the address is available again.
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Second Life',
            'email' => 'me@example.com',
            'password' => 'brand-new-pass',
        ])->assertCreated();
    }

    public function test_deleted_api_key_stops_sending_immediately(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        [, $plaintext] = ApiKey::mint($user, 'prod');

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        $this->withToken($plaintext)->postJson('/v1/emails', [
            'from' => 'hi@acme-shop.com',
            'to' => 'dest@x.com',
            'subject' => 'Hi',
            'text' => 'Hello',
        ])->assertStatus(401);
    }

    public function test_platform_wide_suppressions_survive_the_purge(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        Suppression::create(['user_id' => $user->id, 'address' => 'mine@x.com', 'reason' => 'manual']);
        Suppression::create(['user_id' => null, 'address' => 'global@x.com', 'reason' => 'complaint']);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        $this->assertDatabaseMissing('suppressions', ['address' => 'mine@x.com']);
        // user_id IS NULL applies to every account and is not ours to delete.
        $this->assertDatabaseHas('suppressions', ['address' => 'global@x.com', 'user_id' => null]);
    }

    public function test_domain_shared_with_another_account_keeps_its_ses_identity(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        $other = User::factory()->create();
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'shared.my',
            'ses_tenant_at' => now(),
        ]);
        Domain::create(['user_id' => $other->id, 'domain' => 'shared.my']);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        // Our tenant association goes, but the identity the other account still
        // references must not be torn down.
        $this->assertContains(['dissociate', "user-{$user->id}", 'shared.my'], $this->sesCalls);
        $this->assertNotContains(['delete', 'shared.my'], $this->sesCalls);
    }

    public function test_purging_an_account_spares_the_identity_of_a_domain_it_removed_earlier(): void
    {
        // A verified example.com, removed (soft delete, identity torn down
        // then), later re-added and verified by another account. Purging the
        // first account walks its trashed rows: the stale 'verified' status on
        // that row must not make it delete the new owner's live identity.
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        $newOwner = User::factory()->create();
        $old = Domain::create([
            'user_id' => $user->id, 'domain' => 'example.com',
            'verification_status' => 'verified', 'sending_enabled' => true,
        ]);
        $old->delete();
        $live = Domain::create([
            'user_id' => $newOwner->id, 'domain' => 'example.com',
            'verification_status' => 'verified', 'sending_enabled' => true, 'ses_tenant_at' => now(),
        ]);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        $this->assertNotContains(['delete', 'example.com'], $this->sesCalls);
        $this->assertNotContains(['dissociate', "user-{$newOwner->id}", 'example.com'], $this->sesCalls);
        $this->assertNotNull($live->fresh()->ses_tenant_at);
    }

    public function test_purging_still_deletes_the_identity_of_a_removed_domain_nobody_else_holds(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        Domain::create([
            'user_id' => $user->id, 'domain' => 'gone.my', 'verification_status' => 'verified',
        ])->delete();

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        $this->assertContains(['delete', 'gone.my'], $this->sesCalls);
    }

    public function test_ses_failure_still_completes_the_deletion(): void
    {
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function deleteEmailIdentity(string $domain): void
            {
                throw new \RuntimeException('SES exploded');
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void
            {
                throw new \RuntimeException('SES exploded');
            }
        });

        $user = User::factory()->create(['email' => 'me@example.com', 'password' => 'secret123']);
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'acme-shop.com',
            'ses_tenant_at' => now(),
        ]);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => 'me@example.com',
            'current_password' => 'secret123',
        ])->assertOk();

        // An orphaned SES identity is acceptable; a half-deleted account is not.
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_purged_at_is_not_mass_assignable(): void
    {
        $user = User::factory()->create();

        $user->update(['purged_at' => now(), 'name' => 'Renamed']);

        $this->assertSame('Renamed', $user->refresh()->name);
        $this->assertNull($user->purged_at);
    }
}
