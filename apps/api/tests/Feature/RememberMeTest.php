<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DashboardToken;
use App\Support\TwoFactorChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * "Remember me" on the sign-in form: a remembered session keeps Sanctum's
 * global 30-day lifetime (no per-token expiry), an unremembered one expires
 * after DashboardToken::SHORT_HOURS.
 */
class RememberMeTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(string $plain): PersonalAccessToken
    {
        return PersonalAccessToken::findToken($plain);
    }

    public function test_remembered_login_gets_the_long_lived_token(): void
    {
        User::factory()->create(['email' => 'ali@example.com']);

        $plain = $this->postJson('/api/auth/login', [
            'email' => 'ali@example.com', 'password' => 'password', 'remember' => true,
        ])->assertOk()->json('token');

        $this->assertNull($this->tokenFor($plain)->expires_at);
    }

    public function test_unremembered_login_expires_after_the_short_window(): void
    {
        $this->freezeTime();
        User::factory()->create(['email' => 'ali@example.com']);

        $plain = $this->postJson('/api/auth/login', [
            'email' => 'ali@example.com', 'password' => 'password', 'remember' => false,
        ])->assertOk()->json('token');

        $this->assertSame(
            now()->addHours(DashboardToken::SHORT_HOURS)->format('Y-m-d H:i'),
            $this->tokenFor($plain)->expires_at->format('Y-m-d H:i')
        );

        $this->travel(DashboardToken::SHORT_HOURS + 1)->hours();
        $this->app['auth']->forgetGuards();

        $this->withToken($plain)->getJson('/api/auth/me')->assertUnauthorized();
    }

    /** Older clients send no flag at all - they keep today's behaviour. */
    public function test_omitting_the_flag_means_remembered(): void
    {
        User::factory()->create(['email' => 'ali@example.com']);

        $plain = $this->postJson('/api/auth/login', [
            'email' => 'ali@example.com', 'password' => 'password',
        ])->assertOk()->json('token');

        $this->assertNull($this->tokenFor($plain)->expires_at);
    }

    public function test_a_two_factor_challenge_carries_the_choice(): void
    {
        $user = User::factory()->create();

        $this->assertFalse(TwoFactorChallenge::peek(TwoFactorChallenge::issue($user, false))['remember']);
        $this->assertTrue(TwoFactorChallenge::peek(TwoFactorChallenge::issue($user))['remember']);
    }
}
