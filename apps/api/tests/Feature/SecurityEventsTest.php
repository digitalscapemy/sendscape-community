<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Security actions also send mail; that is covered elsewhere.
        Mail::fake();
    }

    public function test_the_feed_requires_authentication(): void
    {
        $this->getJson('/api/settings/security-events')->assertUnauthorized();
    }

    public function test_signing_in_is_recorded(): void
    {
        $user = User::factory()->create(['password' => 'password123']);

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertOk();

        $this->assertDatabaseHas('security_events', [
            'user_id' => $user->id,
            'event' => 'auth.login',
            'actor_type' => 'user',
        ]);
    }

    public function test_a_failed_sign_in_is_recorded_once_a_minute(): void
    {
        $user = User::factory()->create(['password' => 'password123']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertStatus(422);
        }

        // Write amplification guard: five guesses, one row.
        $this->assertSame(
            1,
            SecurityEvent::where('event', 'auth.login_failed')->count()
        );
    }

    /**
     * An attacker spraying addresses that do not exist must write nothing -
     * otherwise the log becomes the amplification vector it exists to survive.
     */
    public function test_a_failed_sign_in_for_an_unknown_address_writes_nothing(): void
    {
        $this->postJson('/api/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'whatever',
        ])->assertStatus(422);

        $this->assertSame(0, SecurityEvent::count());
    }

    public function test_changing_a_password_and_setting_one_are_different_events(): void
    {
        $withPassword = User::factory()->create(['password' => 'password123']);
        Sanctum::actingAs($withPassword);

        $this->putJson('/api/settings/password', [
            'current_password' => 'password123',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertOk();

        $this->assertDatabaseHas('security_events', [
            'user_id' => $withPassword->id,
            'event' => 'password.changed',
        ]);

        // A Google-only account has no password to confirm - that is a "set".
        // Setting one needs a fresh provider sign-in, i.e. a real new token.
        $google = User::factory()->create(['password' => null, 'google_id' => 'g-1']);
        $this->app['auth']->forgetGuards();

        $this->withToken($google->createToken('dashboard')->plainTextToken)->putJson('/api/settings/password', [
            'password' => 'firstpassword123',
            'password_confirmation' => 'firstpassword123',
        ])->assertOk();

        $this->assertDatabaseHas('security_events', [
            'user_id' => $google->id,
            'event' => 'password.set',
        ]);
    }

    public function test_credential_and_preference_changes_are_recorded(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $key = $this->postJson('/api/api-keys', ['name' => 'Production'])->assertCreated();
        $this->deleteJson('/api/api-keys/'.$key->json('data.id'))->assertOk();
        $this->postJson('/api/smtp-credentials', ['label' => 'Laptop'])->assertCreated();
        $this->patchJson('/api/settings/preferences', [
            'timezone' => 'Asia/Singapore',
            'time_format' => '24',
        ])->assertOk();
        $this->patchJson('/api/settings/profile', ['name' => 'Renamed'])->assertOk();

        foreach ([
            'api_key.created',
            'api_key.revoked',
            'smtp_credential.created',
            'preferences.updated',
            'profile.updated',
        ] as $event) {
            $this->assertDatabaseHas('security_events', [
                'user_id' => $user->id,
                'event' => $event,
            ]);
        }
    }

    /** Secrets must never reach the ledger, only enough to identify the thing. */
    public function test_the_ledger_records_a_prefix_never_a_plaintext_key(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $plaintext = $this->postJson('/api/api-keys', ['name' => 'Production'])
            ->assertCreated()
            ->json('plaintext');

        $row = SecurityEvent::where('event', 'api_key.created')->firstOrFail();

        $this->assertSame('Production', $row->meta['name']);
        $this->assertNotEmpty($row->meta['prefix']);
        $this->assertStringNotContainsString($plaintext, json_encode($row->meta));
    }

    public function test_an_operator_action_is_attributed_and_visible_to_the_customer(): void
    {
        $operator = User::factory()->superadmin()->create();
        $customer = User::factory()->create();

        Sanctum::actingAs($operator);
        $this->postJson("/api/superadmin/users/{$customer->id}/pause", [
            'reason' => 'Bounce rate too high.',
        ])->assertOk();

        $this->assertDatabaseHas('security_events', [
            'user_id' => $customer->id,
            'actor_id' => $operator->id,
            'actor_type' => 'superadmin',
            'event' => 'admin.user_paused',
        ]);

        // The customer sees it happened, but not which operator did it.
        Sanctum::actingAs($customer);
        $row = collect($this->getJson('/api/settings/security-events')->assertOk()->json('data'))
            ->firstWhere('event', 'admin.user_paused');

        $this->assertNotNull($row);
        $this->assertNull($row['actor']);
    }

    /**
     * The allow-list is what stops an internal event added later from leaking
     * into a customer's feed by default.
     */
    public function test_events_outside_the_allow_list_are_not_returned(): void
    {
        $user = User::factory()->create();
        app(SecurityLog::class)->record('admin.integration_updated', $user, [], $user);
        app(SecurityLog::class)->record('auth.login', $user, [], $user);

        Sanctum::actingAs($user);
        $events = collect($this->getJson('/api/settings/security-events')->assertOk()->json('data'));

        $this->assertContains('auth.login', $events->pluck('event')->all());
        $this->assertNotContains('admin.integration_updated', $events->pluck('event')->all());
    }

    public function test_another_users_events_are_invisible(): void
    {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();

        app(SecurityLog::class)->record('auth.login', $theirs, [], $theirs);

        Sanctum::actingAs($mine);
        $this->getJson('/api/settings/security-events')->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * An audit write must never break the action it is auditing. Dropping the
     * table is a blunt way to force the failure, and exactly the shape of the
     * real risk: a migration mid-deploy.
     */
    public function test_a_failed_audit_write_does_not_break_the_action(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        Schema::drop('security_events');

        $this->patchJson('/api/settings/profile', ['name' => 'Still Works'])->assertOk();

        $this->assertSame('Still Works', $user->fresh()->name);
    }

    public function test_pruning_removes_old_rows_and_keeps_recent_ones(): void
    {
        $user = User::factory()->create();

        app(SecurityLog::class)->record('auth.login', $user, [], $user);
        SecurityEvent::query()->update(['created_at' => now()->subDays(200)]);

        app(SecurityLog::class)->record('auth.login', $user, [], $user);

        $this->assertSame(2, SecurityEvent::count());

        $this->artisan('security:prune')->assertSuccessful();

        $this->assertSame(1, SecurityEvent::count());
    }

    public function test_purging_an_account_removes_its_audit_history(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        app(SecurityLog::class)->record('auth.login', $user, [], $user);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/settings/account', [
            'confirmation' => $user->email,
            'current_password' => 'password123',
        ])->assertOk();

        $this->assertSame(0, SecurityEvent::where('user_id', $user->id)->count());
    }
}
