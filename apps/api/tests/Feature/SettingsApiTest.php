<?php

namespace Tests\Feature;

use App\Contracts\QuotaPolicy;
use App\Models\User;
use App\Support\DashboardToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SettingsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function googleOnlyUser(): User
    {
        return User::factory()->create([
            'password' => null,
            'google_id' => 'g-123',
        ]);
    }

    public function test_guest_gets_401_on_both_endpoints(): void
    {
        $this->patchJson('/api/settings/profile', ['name' => 'X'])->assertStatus(401);
        $this->putJson('/api/settings/password', ['password' => 'secret123'])->assertStatus(401);
    }

    public function test_profile_update_changes_name(): void
    {
        $user = User::factory()->create(['name' => 'Old Name']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/settings/profile', ['name' => 'New Name'])
            ->assertOk()
            ->assertJsonPath('data.name', 'New Name');

        $this->assertSame('New Name', $user->refresh()->name);
    }

    public function test_profile_update_rejects_empty_name(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/settings/profile', ['name' => ''])->assertStatus(422);
        $this->patchJson('/api/settings/profile', [])->assertStatus(422);
    }

    public function test_profile_update_ignores_protected_fields(): void
    {
        $user = User::factory()->create(['email' => 'keep@example.com']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/settings/profile', [
            'name' => 'Renamed',
            'email' => 'evil@example.com',
            'plan' => 'enterprise',
            'daily_limit' => 999999,
            'monthly_limit' => 999999,
            'is_superadmin' => true,
        ])->assertOk();

        $user->refresh();
        $this->assertSame('Renamed', $user->name);
        $this->assertSame('keep@example.com', $user->email);
        $this->assertSame('free', $user->plan);
        $defaults = app(QuotaPolicy::class)->signupLimits(new User) + ['daily_limit' => 100, 'monthly_limit' => 5000];
        $this->assertSame($defaults['daily_limit'], $user->daily_limit);
        $this->assertSame($defaults['monthly_limit'], $user->monthly_limit);
        $this->assertFalse($user->is_superadmin);
    }

    public function test_password_change_rejects_wrong_current_password(): void
    {
        $user = User::factory()->create(['password' => 'original-pass']);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/password', [
            'current_password' => 'wrong-pass',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('original-pass', $user->refresh()->password));
    }

    public function test_password_change_requires_current_password(): void
    {
        $user = User::factory()->create(['password' => 'original-pass']);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/password', [
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertStatus(422);
    }

    public function test_password_change_with_correct_current_password(): void
    {
        $user = User::factory()->create(['password' => 'original-pass']);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/password', [
            'current_password' => 'original-pass',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk()->assertJsonPath('data.has_password', true);

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_password_change_requires_confirmation(): void
    {
        $user = User::factory()->create(['password' => 'original-pass']);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/password', [
            'current_password' => 'original-pass',
            'password' => 'new-password',
            'password_confirmation' => 'different',
        ])->assertStatus(422);
    }

    public function test_google_only_account_sets_password_without_current(): void
    {
        $user = $this->googleOnlyUser();
        // A real token minted just now = a fresh provider sign-in.
        $token = $user->createToken('dashboard')->plainTextToken;

        $this->withToken($token)->putJson('/api/settings/password', [
            'password' => 'first-password',
            'password_confirmation' => 'first-password',
        ])->assertOk()->assertJsonPath('data.has_password', true);

        $this->assertTrue(Hash::check('first-password', $user->refresh()->password));
    }

    /**
     * A first password is a new way in. A session that is not a fresh
     * provider sign-in (long-lived, or stolen) must not be able to add one.
     */
    public function test_google_only_account_needs_a_fresh_sign_in_to_set_a_first_password(): void
    {
        $user = $this->googleOnlyUser();
        $token = $user->createToken('dashboard')->plainTextToken;

        $this->travel(DashboardToken::RECENT_SIGNIN_MINUTES + 1)->minutes();

        $this->withToken($token)->putJson('/api/settings/password', [
            'password' => 'first-password',
            'password_confirmation' => 'first-password',
        ])->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'sign in again'));

        $this->assertNull($user->refresh()->password);
    }

    public function test_a_session_without_a_stored_token_cannot_set_a_first_password(): void
    {
        $user = $this->googleOnlyUser();
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/password', [
            'password' => 'first-password',
            'password_confirmation' => 'first-password',
        ])->assertForbidden();

        $this->assertNull($user->refresh()->password);
    }

    public function test_password_change_revokes_other_tokens_but_keeps_current(): void
    {
        $user = User::factory()->create(['password' => 'original-pass']);
        $tokenA = $user->createToken('dashboard');
        $tokenB = $user->createToken('dashboard');

        $this->withToken($tokenA->plainTextToken)
            ->putJson('/api/settings/password', [
                'current_password' => 'original-pass',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertOk();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $tokenA->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenB->accessToken->id]);
    }

    public function test_me_exposes_has_password_for_both_account_types(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.has_password', true);

        Sanctum::actingAs($this->googleOnlyUser());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.has_password', false);
    }
}
