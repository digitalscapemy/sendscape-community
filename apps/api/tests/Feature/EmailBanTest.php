<?php

namespace Tests\Feature;

use App\Models\BannedEmail;
use App\Models\Setting;
use App\Models\User;
use App\Services\EmailBans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class EmailBanTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ali Bakar',
            'email' => 'ali@example.com',
            'password' => 'password1234',
            'accept_terms' => true,
        ], $overrides);
    }

    private function deleteAndBan(User $user): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->deleteJson("/api/superadmin/users/{$user->id}", [
            'confirm_email' => $user->email,
            'ban' => true,
            'reason' => 'spam',
        ])->assertOk()->assertJsonPath('data.banned', true);

        // Back to a guest for the signup attempts that follow.
        $this->app['auth']->forgetGuards();
    }

    public function test_normalisation_folds_the_usual_evasions(): void
    {
        $this->assertSame(EmailBans::hash('ali@example.com'), EmailBans::hash('  ALI+promo@Example.com '));
        $this->assertSame(EmailBans::hash('alibakar@gmail.com'), EmailBans::hash('ali.bakar+x@googlemail.com'));
        // Dots are only meaningless at Gmail.
        $this->assertNotSame(EmailBans::hash('alibakar@example.com'), EmailBans::hash('ali.bakar@example.com'));
        $this->assertSame('al***@example.com', EmailBans::hint('Ali@Example.com'));
    }

    public function test_delete_with_ban_blocks_re_registration_including_variants(): void
    {
        $user = User::factory()->create(['email' => 'ali@example.com']);
        $this->deleteAndBan($user);

        $this->assertDatabaseMissing('users', ['email' => 'ali@example.com']);
        $ban = BannedEmail::first();
        $this->assertSame('al***@example.com', $ban->email_hint);
        $this->assertSame('spam', $ban->reason);

        foreach (['ali@example.com', 'ALI@example.com', 'ali+again@example.com'] as $i => $email) {
            $this->postJson('/api/auth/register', $this->payload(['email' => $email]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('email');
        }

        $this->assertDatabaseCount('users', 1); // only the operator
    }

    public function test_unban_allows_signup_again(): void
    {
        $user = User::factory()->create(['email' => 'ali@example.com']);
        $this->deleteAndBan($user);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $ban = BannedEmail::first();
        $this->deleteJson("/api/superadmin/bans/{$ban->id}")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/auth/register', $this->payload())->assertCreated();
    }

    public function test_preemptive_ban_and_search_by_exact_email(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson('/api/superadmin/bans', ['email' => 'spammer@example.com', 'reason' => 'known'])
            ->assertCreated()
            ->assertJsonPath('data.email_hint', 'sp***@example.com');

        $this->getJson('/api/superadmin/bans?email=SPAMMER@example.com')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/superadmin/bans?email=other@example.com')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('security_events', ['event' => 'admin.email_banned']);
    }

    public function test_preemptive_ban_refuses_a_live_account(): void
    {
        $user = User::factory()->create(['email' => 'live@example.com']);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson('/api/superadmin/bans', ['email' => 'live@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'account_exists')
            ->assertJsonPath('user_id', $user->id);
    }

    public function test_google_signup_with_a_banned_address_is_refused(): void
    {
        app(EmailBans::class)->ban('aina@example.com');

        Setting::set('google.client_id', 'db-id.apps.googleusercontent.com');
        Setting::set('google.client_secret', 'db-secret');
        Setting::set('google.enabled', '1');

        $provider = Mockery::mock(GoogleProvider::class);
        Socialite::shouldReceive('buildProvider')->andReturn($provider);
        $provider->shouldReceive('stateless')->andReturnSelf()
            ->shouldReceive('user')->andReturn((new SocialiteUser)->map([
                'id' => 'google-uid-123',
                'name' => 'Aina',
                'nickname' => null,
                'email' => 'aina+x@example.com',
                'avatar' => null,
            ])->setRaw(['email_verified' => true]));

        $location = $this->get('/api/auth/google/callback'.$this->loginState())->assertRedirect()->headers->get('Location');

        $this->assertStringEndsWith('/login?error=account-banned', $location);
        $this->assertDatabaseMissing('users', ['google_id' => 'google-uid-123']);
    }
}
