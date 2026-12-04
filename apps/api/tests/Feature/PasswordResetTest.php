<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Mail\SecurityAlert;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
    }

    public function test_a_known_address_gets_a_reset_link_through_the_platform_mailer(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com']);

        $this->postJson('/api/auth/forgot-password', ['email' => 'ME@example.com'])->assertOk();

        Mail::assertQueued(PasswordResetMail::class, fn ($m) => $m->user->is($user) && $m->token !== '');
        $this->assertTrue(SecurityEvent::where('user_id', $user->id)->where('event', 'password.reset_requested')->exists());
    }

    public function test_an_unknown_address_gets_the_same_answer_and_no_mail(): void
    {
        User::factory()->create(['email' => 'me@example.com']);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'me@example.com'])->assertOk();
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk();

        $this->assertSame($known->json(), $unknown->json());
        Mail::assertQueuedCount(1);
    }

    public function test_google_only_and_purged_accounts_are_skipped_silently(): void
    {
        User::factory()->create(['email' => 'google@example.com', 'password' => null]);
        $purged = User::factory()->create(['email' => 'gone@example.com']);
        $purged->forceFill(['purged_at' => now()])->save();

        $this->postJson('/api/auth/forgot-password', ['email' => 'google@example.com'])->assertOk();
        $this->postJson('/api/auth/forgot-password', ['email' => 'gone@example.com'])->assertOk();

        Mail::assertNothingQueued();
    }

    public function test_a_valid_token_resets_the_password_and_signs_every_session_out(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com']);
        $user->createToken('dashboard');
        $user->createToken('laptop');
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => 'me@example.com',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('new-password-123', $user->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(SecurityEvent::where('user_id', $user->id)->where('event', 'password.reset')->exists());
        Mail::assertQueued(SecurityAlert::class, fn ($m) => $m->event === 'security.password_changed');

        // One-shot: the same token is dead.
        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => 'me@example.com',
            'password' => 'another-password-1',
            'password_confirmation' => 'another-password-1',
        ])->assertStatus(422);
    }

    public function test_a_bad_token_is_refused(): void
    {
        User::factory()->create(['email' => 'me@example.com']);

        $this->postJson('/api/auth/reset-password', [
            'token' => 'nonsense',
            'email' => 'me@example.com',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    public function test_the_new_password_must_be_confirmed_and_long_enough(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com']);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token, 'email' => 'me@example.com', 'password' => 'short', 'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);
    }
}
