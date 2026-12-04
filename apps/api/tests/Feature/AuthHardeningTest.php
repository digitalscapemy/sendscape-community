<?php

namespace Tests\Feature;

use App\Contracts\QuotaPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Login is throttled (keyed by email+ip); isolate from other tests.
        Cache::flush();
    }

    public function test_operator_columns_are_not_mass_assignable(): void
    {
        // Even if these ever reached a create()/fill() from user input, they
        // must be ignored - only forceFill (operator paths) may set them.
        $user = User::create([
            'name' => 'Mallory',
            'email' => 'mallory@example.com',
            'password' => 'password123',
            'daily_limit' => 999999,
            'monthly_limit' => 999999,
            'is_paused' => true,
            'plan' => 'enterprise',
            'is_superadmin' => true,
        ]);

        $user->refresh();
        $defaults = app(QuotaPolicy::class)->signupLimits(new User) + ['daily_limit' => 100, 'monthly_limit' => 5000];
        $this->assertSame($defaults['daily_limit'], $user->daily_limit, 'daily_limit should keep its default');
        $this->assertSame($defaults['monthly_limit'], $user->monthly_limit);
        $this->assertFalse((bool) $user->is_paused);
        $this->assertSame('free', $user->plan);
        $this->assertFalse((bool) $user->is_superadmin);
    }

    /**
     * Pause is the SENDING kill switch, not a lockout (that is suspension):
     * an auto-paused customer must reach the dashboard to see why. Deleting
     * the account stays refused, so pause cannot be escaped by starting over.
     */
    public function test_a_paused_account_signs_in_but_cannot_delete_itself(): void
    {
        $user = User::factory()->create(['email' => 'paused@example.com']);
        $user->forceFill(['is_paused' => true, 'paused_reason' => 'reputation'])->save();

        $token = $this->postJson('/api/auth/login', ['email' => 'paused@example.com', 'password' => 'password'])
            ->assertOk()
            ->json('token');
        $this->assertNotEmpty($token);

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.is_paused', true);

        $this->withToken($token)->deleteJson('/api/settings/account', ['password' => 'password', 'confirm' => 'paused@example.com'])
            ->assertStatus(403);
    }

    public function test_a_suspended_account_signs_in_to_limited_mode_only(): void
    {
        $user = User::factory()->create(['email' => 'locked@example.com']);
        $user->forceFill(['suspended_at' => now(), 'suspended_reason' => 'abuse'])->save();

        // Signs in - to read the reason and appeal - but is flagged suspended,
        // and every route outside limited mode answers 403 (SuspensionTest).
        $this->postJson('/api/auth/login', ['email' => 'locked@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.is_suspended', true);
    }

    public function test_login_gives_the_same_response_for_unknown_and_wrong_password(): void
    {
        User::factory()->create(['email' => 'real@example.com']); // factory password = "password"

        $unknown = $this->postJson('/api/auth/login', [
            'email' => 'nobody@example.com', 'password' => 'whatever',
        ])->assertStatus(422);

        $wrong = $this->postJson('/api/auth/login', [
            'email' => 'real@example.com', 'password' => 'wrong-password',
        ])->assertStatus(422);

        // No enumeration signal: identical error body for both cases.
        $this->assertSame($unknown->json('message'), $wrong->json('message'));
        $this->assertSame($unknown->json('errors'), $wrong->json('errors'));
    }

    public function test_correct_credentials_still_log_in(): void
    {
        User::factory()->create(['email' => 'real@example.com']); // factory password = "password"

        $this->postJson('/api/auth/login', [
            'email' => 'real@example.com', 'password' => 'password',
        ])->assertOk()->assertJsonStructure(['token', 'user']);
    }
}
