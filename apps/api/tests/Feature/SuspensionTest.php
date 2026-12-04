<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Membership;
use App\Models\SmtpCredential;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Suspension is a full lockout: every door a customer can use is shut,
 * unlike pause, which only stops sending.
 */
class SuspensionTest extends TestCase
{
    use RefreshDatabase;

    protected function suspended(array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['password' => 'password1234']);
        $user->forceFill(['suspended_at' => now(), 'suspended_reason' => 'abuse'])->save();

        return $user;
    }

    public function test_suspended_user_signs_in_to_limited_mode(): void
    {
        $user = $this->suspended();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password1234'])
            ->assertOk()
            ->assertJsonPath('user.is_suspended', true)
            ->assertJsonPath('user.suspended_reason', 'abuse');
    }

    public function test_wrong_password_on_a_suspended_account_does_not_reveal_suspension(): void
    {
        $user = $this->suspended();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'nope-nope'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
    }

    public function test_a_surviving_token_is_refused_everywhere_in_the_dashboard(): void
    {
        $user = $this->suspended();
        Sanctum::actingAs($user);

        // Limited mode: who am I, my health, my appeals - nothing else.
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.is_suspended', true);
        $this->getJson('/api/health')->assertOk();
        $this->getJson('/api/appeals')->assertOk();
        $this->getJson('/api/overview')->assertStatus(403)->assertJsonPath('error', 'account_suspended');
        $this->patchJson('/api/settings/profile', ['name' => 'x'])->assertStatus(403);
        $this->getJson('/api/api-keys')->assertStatus(403);
    }

    public function test_api_keys_stop_working(): void
    {
        $user = $this->suspended();
        [, $plaintext] = ApiKey::mint($user, 'prod');

        $this->withToken($plaintext)->getJson('/v1/emails')
            ->assertStatus(403)
            ->assertJsonPath('error', 'account_suspended');
    }

    public function test_smtp_credentials_stop_working(): void
    {
        config(['services.internal.smtp_daemon_token' => 'test-daemon-token']);
        Cache::flush();
        $user = $this->suspended();
        [$cred, $password] = SmtpCredential::mint($user);

        $this->postJson('/api/internal/smtp/auth', ['username' => $cred->username, 'password' => $password], [
            'X-Daemon-Token' => 'test-daemon-token',
        ])->assertStatus(401)->assertJsonPath('error', 'account_suspended');
    }

    public function test_suspended_user_is_not_active_for_sending(): void
    {
        $user = $this->suspended();

        $this->assertFalse($user->isActive());
    }

    public function test_unsuspending_restores_access(): void
    {
        $user = $this->suspended();
        $user->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password1234'])->assertOk();
        $this->assertTrue($user->fresh()->isActive());
    }

    public function test_a_team_member_cannot_act_as_a_suspended_account(): void
    {
        $owner = User::factory()->create(['name' => 'acme']);
        $member = User::factory()->create(['name' => 'helper']);
        Membership::createOwner($member);
        (new Membership)->forceFill([
            'account_user_id' => $owner->id,
            'member_user_id' => $member->id,
            'role' => Roles::VIEWER,
            'status' => Membership::STATUS_ACTIVE,
            'accepted_at' => now(),
        ])->save();

        Sanctum::actingAs($member);
        $this->withHeader('X-Sendscape-Account', (string) $owner->id)->getJson('/api/overview')->assertOk();

        $owner->forceFill(['suspended_at' => now()])->save();

        $this->withHeader('X-Sendscape-Account', (string) $owner->id)->getJson('/api/overview')
            ->assertStatus(403)
            ->assertJsonPath('error', 'account_forbidden');

        // Hidden from the switcher; /auth/me falls back to the member's own account.
        $me = $this->withHeader('X-Sendscape-Account', (string) $owner->id)->getJson('/api/auth/me')->assertOk();
        $this->assertNotContains($owner->id, collect($me->json('accounts'))->pluck('id')->all());

        // The member's own account is unaffected.
        $this->flushHeaders();
        $this->getJson('/api/overview')->assertOk();
    }

    public function test_suspended_user_gets_no_reset_link(): void
    {
        $user = $this->suspended();
        // After the suspension itself, which mails its own notice.
        \Illuminate\Support\Facades\Mail::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();

        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }
}
