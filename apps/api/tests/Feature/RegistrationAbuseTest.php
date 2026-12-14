<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\NotDisposableEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The anti-spam rails on the one unauthenticated route that creates rows.
 *
 * Registration used to carry a single control - throttle:auth - whose
 * per-email bucket never fills during a signup flood, because every attempt
 * brings a fresh address.
 */
class RegistrationAbuseTest extends TestCase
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

    private function enableTurnstile(): void
    {
        config([
            'security.turnstile.site_key' => 'site-key',
            'security.turnstile.secret' => 'secret-key',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Turnstile
    |--------------------------------------------------------------------------
    */

    /** Unconfigured is the shipped state, and it must not block anyone. */
    public function test_registration_works_when_turnstile_is_not_configured(): void
    {
        Http::fake();

        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        // No token supplied, and crucially no outbound verify call to make.
        Http::assertNothingSent();
    }

    public function test_a_missing_token_is_refused_once_turnstile_is_configured(): void
    {
        $this->enableTurnstile();

        $this->postJson('/api/auth/register', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('turnstile_token');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_token_cloudflare_rejects_is_refused(): void
    {
        $this->enableTurnstile();
        Http::fake([
            'challenges.cloudflare.com/*' => Http::response([
                'success' => false,
                'error-codes' => ['invalid-input-response'],
            ]),
        ]);

        $this->postJson('/api/auth/register', $this->payload(['turnstile_token' => 'nope']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('turnstile_token');

        $this->assertDatabaseCount('users', 0);
    }

    /**
     * Account enumeration: without solving the challenge, a caller must learn
     * nothing about the address - not "already taken", not any other email
     * verdict. Only the anti-spam error comes back.
     */
    public function test_a_failed_challenge_reveals_nothing_about_an_existing_email(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $this->enableTurnstile();
        Http::fake([
            'challenges.cloudflare.com/*' => Http::response(['success' => false]),
        ]);

        foreach ([[], ['turnstile_token' => 'nope']] as $token) {
            $errors = $this->postJson('/api/auth/register', $this->payload(['email' => 'taken@example.com'] + $token))
                ->assertStatus(422)
                ->json('errors');

            $this->assertSame(['turnstile_token'], array_keys($errors));
        }

        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_token_cloudflare_accepts_goes_through(): void
    {
        $this->enableTurnstile();
        Http::fake([
            'challenges.cloudflare.com/*' => Http::response(['success' => true]),
        ]);

        $this->postJson('/api/auth/register', $this->payload(['turnstile_token' => 'good']))
            ->assertCreated();

        Http::assertSent(fn ($request) => $request['secret'] === 'secret-key'
            && $request['response'] === 'good');
        // Verified exactly once: Turnstile tokens are single-use, so a second
        // siteverify of the same token would fail a legitimate signup.
        Http::assertSentCount(1);
    }

    /**
     * Fails CLOSED. An outage is rare; a check anyone can switch off by making
     * it unreachable is not a check.
     */
    public function test_an_unreachable_verifier_refuses_the_registration(): void
    {
        $this->enableTurnstile();
        Http::fake(function () {
            throw new \RuntimeException('connection refused');
        });

        $this->postJson('/api/auth/register', $this->payload(['turnstile_token' => 'good']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('turnstile_token');

        $this->assertDatabaseCount('users', 0);
    }

    /** The public half has to reach the browser; the secret must never. */
    public function test_auth_config_exposes_only_the_site_key(): void
    {
        $this->enableTurnstile();

        $body = $this->getJson('/api/auth/config')->assertOk()->json();

        $this->assertSame('site-key', $body['turnstile_site_key']);
        $this->assertStringNotContainsString('secret-key', json_encode($body));
    }

    /** Half-configured is off: a site key with no secret verifies nothing. */
    public function test_auth_config_hides_the_site_key_when_half_configured(): void
    {
        config([
            'security.turnstile.site_key' => 'site-key',
            'security.turnstile.secret' => null,
        ]);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJson(['turnstile_site_key' => null]);
    }

    /*
    |--------------------------------------------------------------------------
    | Disposable addresses
    |--------------------------------------------------------------------------
    */

    public function test_a_disposable_address_is_refused(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['email' => 'ali@mailinator.com']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 0);
    }

    /** One list entry has to cover the subdomains the provider hands out. */
    public function test_a_disposable_subdomain_is_refused(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['email' => 'ali@team.mailinator.com']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_case_does_not_get_past_the_list(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['email' => 'ali@MailInator.COM']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_an_ordinary_address_is_accepted(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['email' => 'ali@gmail.com']))
            ->assertCreated();
    }

    /** A near-miss must not be swept up with the provider it resembles. */
    public function test_a_lookalike_domain_is_not_blocked(): void
    {
        $this->assertTrue(NotDisposableEmail::isDisposable('mailinator.com'));
        $this->assertTrue(NotDisposableEmail::isDisposable('team.mailinator.com'));
        $this->assertFalse(NotDisposableEmail::isDisposable('mailinator.com.my'));
        $this->assertFalse(NotDisposableEmail::isDisposable('xmailinator.com'));
    }

    /*
    |--------------------------------------------------------------------------
    | Origin and rate
    |--------------------------------------------------------------------------
    */

    public function test_the_signup_ip_is_recorded(): void
    {
        $this->postJson('/api/auth/register', $this->payload(), ['REMOTE_ADDR' => '203.0.113.9'])
            ->assertCreated();

        $this->assertSame('203.0.113.9', User::sole()->signup_ip);
    }

    /**
     * Production shape: Cloudflare -> Traefik (a private address) -> nginx -> PHP.
     * Without the edge header every visitor resolved to the Traefik hop.
     */
    public function test_the_signup_ip_is_the_cloudflare_visitor_behind_the_proxy_chain(): void
    {
        $this->postJson('/api/auth/register', $this->payload(), [
            'REMOTE_ADDR' => '10.11.0.9',
            'X-Forwarded-For' => '172.70.1.1, 10.11.0.6',
            'CF-Connecting-IP' => '203.0.113.50',
        ])->assertCreated();

        $this->assertSame('203.0.113.50', User::sole()->signup_ip);
    }

    public function test_two_visitors_behind_the_same_proxy_get_their_own_ips(): void
    {
        foreach (['203.0.113.50' => 'a@example.com', '198.51.100.7' => 'b@example.com'] as $ip => $email) {
            $this->postJson('/api/auth/register', $this->payload(['email' => $email]), [
                'REMOTE_ADDR' => '10.11.0.9',
                'X-Forwarded-For' => '172.70.1.1, 10.11.0.6',
                'CF-Connecting-IP' => $ip,
            ])->assertCreated();
        }

        $this->assertSame('203.0.113.50', User::where('email', 'a@example.com')->value('signup_ip'));
        $this->assertSame('198.51.100.7', User::where('email', 'b@example.com')->value('signup_ip'));
    }

    /** Only an internal proxy may vouch for the visitor. */
    public function test_the_edge_header_is_ignored_from_a_public_peer(): void
    {
        $this->postJson('/api/auth/register', $this->payload(), [
            'REMOTE_ADDR' => '198.51.100.99',
            'CF-Connecting-IP' => '1.2.3.4',
        ])->assertCreated();

        $this->assertSame('198.51.100.99', User::sole()->signup_ip);
    }

    /**
     * Production as measured 2026-11-11: the image's nginx had already set
     * REMOTE_ADDR to the visitor, and TrustProxies returned the last forwarded
     * hop (Traefik) instead.
     */
    public function test_a_peer_nginx_already_resolved_is_kept(): void
    {
        $this->postJson('/api/auth/register', $this->payload(), [
            'REMOTE_ADDR' => '203.0.113.6',
            'X-Forwarded-For' => '203.0.113.6, 108.162.226.26, 10.11.0.6',
            'CF-Connecting-IP' => '203.0.113.6',
        ])->assertCreated();

        $this->assertSame('203.0.113.6', User::sole()->signup_ip);
    }

    /** The direct api host path, where the last hop was a Cloudflare edge. */
    public function test_a_cloudflare_edge_is_never_recorded_as_the_visitor(): void
    {
        $this->postJson('/api/auth/register', $this->payload(), [
            'REMOTE_ADDR' => '203.0.113.77',
            'X-Forwarded-For' => '203.0.113.77, 162.158.88.77',
        ])->assertCreated();

        $this->assertSame('203.0.113.77', User::sole()->signup_ip);
    }

    /** A visitor reaching PHP directly cannot pick their IP with the header. */
    public function test_a_public_peer_cannot_claim_another_ip_by_header(): void
    {
        $this->postJson('/api/auth/register', $this->payload(), [
            'REMOTE_ADDR' => '198.51.100.99',
            'X-Forwarded-For' => '1.2.3.4',
        ])->assertCreated();

        $this->assertSame('198.51.100.99', User::sole()->signup_ip);
    }

    public function test_a_malformed_edge_header_is_ignored(): void
    {
        $this->postJson('/api/auth/register', $this->payload(), [
            'REMOTE_ADDR' => '10.11.0.9',
            'X-Forwarded-For' => '203.0.113.9',
            'CF-Connecting-IP' => 'not-an-ip',
        ])->assertCreated();

        $this->assertSame('203.0.113.9', User::sole()->signup_ip);
    }

    /** The client must not be able to claim its own origin. */
    public function test_the_signup_ip_cannot_be_set_from_the_payload(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['signup_ip' => '1.2.3.4']))
            ->assertCreated();

        $this->assertNotSame('1.2.3.4', User::sole()->signup_ip);
    }

    /**
     * The limit the `auth` limiter could not enforce: a fresh address every
     * time never fills a per-email bucket.
     */
    public function test_registrations_from_one_address_are_capped_per_hour(): void
    {
        config(['security.register_rate.per_hour' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/register', $this->payload([
                'email' => "spam{$i}@example.com",
            ]), ['REMOTE_ADDR' => '198.51.100.7'])->assertCreated();
        }

        $this->postJson('/api/auth/register', $this->payload([
            'email' => 'spamx@example.com',
        ]), ['REMOTE_ADDR' => '198.51.100.7'])->assertStatus(429);

        $this->assertDatabaseCount('users', 3);
    }

    /** The cap is per address, so one flooder must not lock out everyone else. */
    public function test_another_address_is_unaffected_by_a_neighbours_cap(): void
    {
        config(['security.register_rate.per_hour' => 1]);

        $this->postJson('/api/auth/register', $this->payload(), ['REMOTE_ADDR' => '198.51.100.7'])
            ->assertCreated();

        $this->postJson('/api/auth/register', $this->payload([
            'email' => 'someone@example.com',
        ]), ['REMOTE_ADDR' => '198.51.100.8'])->assertCreated();
    }
}
