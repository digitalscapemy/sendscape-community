<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailMail;
use App\Mail\WelcomeEmail;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\EmailVerification;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        // Domain creation talks to SES; keep it offline.
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function createDomainIdentity(string $domain): array
            {
                return ['tokens' => ['a', 'b', 'c'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFrom): void {}

            public function setNotificationTopics(string $domain): bool
            {
                return false;
            }
        });
    }

    protected function unverified(): User
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        Sanctum::actingAs($user);

        return $user;
    }

    /** Issue a code and fish the plaintext out of the queued mail. */
    protected function issueCode(User $user): string
    {
        app(EmailVerification::class)->issue($user);

        return $this->lastCode();
    }

    protected function lastCode(): string
    {
        $code = null;
        Mail::assertQueued(VerifyEmailMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    public function test_an_unverified_account_is_locked_out_of_the_whole_dashboard(): void
    {
        $this->unverified();

        $this->getJson('/api/domains')->assertStatus(403)->assertJsonPath('error', 'email_unverified');
        $this->getJson('/api/overview')->assertStatus(403)->assertJsonPath('error', 'email_unverified');
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'example.com'])->assertStatus(403);
        $this->postJson('/api/api-keys', ['name' => 'k'])->assertStatus(403);
        $this->postJson('/api/smtp-credentials', ['label' => 'app'])->assertStatus(403);
        $this->getJson('/api/settings/sessions')->assertStatus(403);
    }

    public function test_the_verification_screen_routes_stay_open(): void
    {
        $this->unverified();

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.email_verified', false);
        $this->postJson('/api/auth/resend-verification')->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
    }

    public function test_a_superadmin_is_never_gated(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create(['email_verified_at' => null]));

        $this->getJson('/api/domains')->assertOk();
    }

    public function test_a_verified_address_passes_the_gate(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/api-keys', ['name' => 'k'])->assertCreated();
    }

    public function test_registering_mails_a_code_and_the_right_code_verifies_and_welcomes(): void
    {
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'New', 'email' => 'new@example.com', 'password' => 'password-123',
        ])->assertCreated();

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        Mail::assertNotQueued(WelcomeEmail::class);

        $code = $this->lastCode();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        // Never stored in clear.
        $this->assertNotSame($code, $user->email_verification_code);

        Sanctum::actingAs($user);
        $this->postJson('/api/auth/verify-email', ['code' => $code])
            ->assertOk()->assertJsonPath('data.email_verified', true);

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->email_verification_code);
        Mail::assertQueued(WelcomeEmail::class, 1);
        $this->assertSame(1, SecurityEvent::where('user_id', $user->id)->where('event', 'email.verified')->count());

        $this->getJson('/api/domains')->assertOk();
    }

    public function test_a_wrong_code_is_refused_and_five_burn_the_code(): void
    {
        $user = $this->unverified();
        $code = $this->issueCode($user);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/verify-email', ['code' => $wrong])
                ->assertStatus(422)->assertJsonPath('errors.code.0', 'That code is not right. Check the email and try again.');
        }
        $this->postJson('/api/auth/verify-email', ['code' => $wrong])
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Too many wrong codes. Request a new one, or try again tomorrow if this keeps happening.');

        // Even the right code is dead now.
        $this->postJson('/api/auth/verify-email', ['code' => $code])->assertStatus(422);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_fresh_codes_do_not_reset_a_daily_guess_budget(): void
    {
        // Each new code resets the per-code counter, so without a daily cap
        // 5 guesses a minute could run for ever.
        $user = $this->unverified();
        $service = app(EmailVerification::class);

        for ($round = 0; $round < EmailVerification::DAILY_WRONG_ATTEMPTS / EmailVerification::MAX_ATTEMPTS; $round++) {
            $this->travel(EmailVerification::COOLDOWN_SECONDS + 1)->seconds();
            $this->assertTrue($service->issue($user->fresh())['sent']);
            for ($i = 0; $i < EmailVerification::MAX_ATTEMPTS; $i++) {
                $service->attempt($user->fresh(), 'xxxxxx'); // never a valid code
            }
        }

        $this->travel(EmailVerification::COOLDOWN_SECONDS + 1)->seconds();
        $service->issue($user->fresh());
        $this->assertSame('too_many_attempts', $service->attempt($user->fresh(), $this->lastCode()));
        $this->assertNull($user->fresh()->email_verified_at);

        $this->travel(1)->days();
        $service->issue($user->fresh());
        $this->assertNull($service->attempt($user->fresh(), $this->lastCode()));
    }

    public function test_codes_are_capped_per_day(): void
    {
        $user = $this->unverified();
        $service = app(EmailVerification::class);

        for ($i = 0; $i < EmailVerification::DAILY_CODES; $i++) {
            $this->travel(EmailVerification::COOLDOWN_SECONDS + 1)->seconds();
            $this->assertTrue($service->issue($user->fresh())['sent']);
        }

        $this->travel(EmailVerification::COOLDOWN_SECONDS + 1)->seconds();
        $this->assertFalse($service->issue($user->fresh())['sent']);
    }

    public function test_an_expired_code_is_refused(): void
    {
        $user = $this->unverified();
        $code = $this->issueCode($user);

        $this->travel(EmailVerification::TTL_MINUTES + 1)->minutes();

        $this->postJson('/api/auth/verify-email', ['code' => $code])
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'This code has expired. Request a new one.');
    }

    public function test_a_malformed_code_is_a_validation_error(): void
    {
        $this->unverified();

        $this->postJson('/api/auth/verify-email', ['code' => '12ab'])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_code_does_not_survive_an_email_change(): void
    {
        $user = $this->unverified();
        $code = $this->issueCode($user);

        $user->forceFill(['email' => 'other@example.com'])->save();

        $this->postJson('/api/auth/verify-email', ['code' => $code])->assertStatus(422);
    }

    public function test_resend_is_cooled_down_and_a_new_code_replaces_the_old(): void
    {
        $user = $this->unverified();

        $this->postJson('/api/auth/resend-verification')->assertOk()->assertJsonPath('sent', true);
        $this->postJson('/api/auth/resend-verification')->assertOk()->assertJsonPath('sent', false);
        Mail::assertQueued(VerifyEmailMail::class, 1);

        $first = $user->fresh()->email_verification_code;
        $this->travel(EmailVerification::COOLDOWN_SECONDS + 1)->seconds();

        $this->postJson('/api/auth/resend-verification')->assertOk()->assertJsonPath('sent', true);
        Mail::assertQueued(VerifyEmailMail::class, 2);
        $this->assertNotSame($first, $user->fresh()->email_verification_code);
    }

    public function test_resending_for_a_verified_address_sends_nothing(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/auth/resend-verification')->assertOk();

        Mail::assertNothingQueued();
    }

    public function test_the_superadmin_override_kills_the_pending_code_and_welcomes(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $this->issueCode($user);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/verify-email")->assertOk();

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->email_verification_code);
        Mail::assertQueued(WelcomeEmail::class, 1);
        $this->assertSame(1, SecurityEvent::where('user_id', $user->id)->where('event', 'admin.email_verified')->count());
    }

    public function test_superadmin_can_list_only_unverified_accounts(): void
    {
        $spam = User::factory()->create(['email_verified_at' => null]);
        $real = User::factory()->create();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $ids = collect($this->getJson('/api/superadmin/users?status=unverified')->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($spam->id));
        $this->assertFalse($ids->contains($real->id));
    }

    public function test_the_legacy_signed_link_still_verifies(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);

        $this->get($user->emailVerificationUrl())->assertRedirect();

        $this->assertNotNull($user->fresh()->email_verified_at);
        Mail::assertQueued(WelcomeEmail::class, 1);
    }

    public function test_a_tampered_link_does_not_verify(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);

        $url = $user->emailVerificationUrl();
        $this->get(str_replace('/verify-email/'.$user->id.'/', '/verify-email/'.$user->id.'/x', $url))->assertStatus(403);
        $this->get(preg_replace('/signature=\w+/', 'signature=deadbeef', $url))->assertStatus(403);

        $this->assertNull($user->fresh()->email_verified_at);
    }
}
