<?php

namespace Tests\Feature;

use App\Models\SmtpCredential;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The internal SMTP auth endpoint must never rate-limit SUCCESSFUL logins:
 * SMTP clients legitimately open a fresh connection (with AUTH) per message,
 * so a campaign authenticating many times a minute is normal. Only failed
 * password attempts count toward the brute-force lockout, keyed per
 * username + connecting client IP. Regression coverage for the 2026-07-27
 * incident where a customer campaign got 535s from the old 10-req/min throttle.
 */
class SmtpAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.smtp_daemon_token' => 'test-daemon-token']);
        // The lockout counters live in the cache; isolate between tests.
        Cache::flush();
    }

    protected function auth(array $payload, bool $withToken = true)
    {
        $headers = $withToken ? ['X-Daemon-Token' => 'test-daemon-token'] : [];

        return $this->postJson('/api/internal/smtp/auth', $payload, $headers);
    }

    protected function mintCredential(): array
    {
        [$cred, $password] = SmtpCredential::mint(User::factory()->create());

        return [$cred->username, $password];
    }

    public function test_successful_logins_are_never_rate_limited(): void
    {
        [$username, $password] = $this->mintCredential();

        // Well past the old 10/min throttle - every attempt must succeed.
        for ($i = 0; $i < 15; $i++) {
            $this->auth([
                'username' => $username,
                'password' => $password,
                'client_ip' => '203.0.113.7',
            ])->assertOk()->assertJson(['ok' => true]);
        }
    }

    public function test_repeated_failed_attempts_lock_out_with_429(): void
    {
        [$username] = $this->mintCredential();

        for ($i = 0; $i < 10; $i++) {
            $this->auth([
                'username' => $username,
                'password' => 'wrong-password',
                'client_ip' => '203.0.113.7',
            ])->assertStatus(401);
        }

        $this->auth([
            'username' => $username,
            'password' => 'wrong-password',
            'client_ip' => '203.0.113.7',
        ])->assertStatus(429)
            ->assertJson(['ok' => false, 'error' => 'rate_limited'])
            ->assertJsonStructure(['retry_after']);
    }

    public function test_successful_login_clears_the_failure_counter(): void
    {
        [$username, $password] = $this->mintCredential();

        for ($i = 0; $i < 9; $i++) {
            $this->auth([
                'username' => $username,
                'password' => 'wrong-password',
                'client_ip' => '203.0.113.7',
            ])->assertStatus(401);
        }

        $this->auth([
            'username' => $username,
            'password' => $password,
            'client_ip' => '203.0.113.7',
        ])->assertOk();

        // Counter reset: another batch of failures starts from zero instead of
        // tripping the lockout on the first one.
        $this->auth([
            'username' => $username,
            'password' => 'wrong-password',
            'client_ip' => '203.0.113.7',
        ])->assertStatus(401);
    }

    public function test_lockout_is_scoped_to_the_client_ip(): void
    {
        [$username, $password] = $this->mintCredential();

        // An attacker hammering from one IP locks out that IP only...
        for ($i = 0; $i < 10; $i++) {
            $this->auth([
                'username' => $username,
                'password' => 'wrong-password',
                'client_ip' => '198.51.100.99',
            ])->assertStatus(401);
        }
        $this->auth([
            'username' => $username,
            'password' => $password,
            'client_ip' => '198.51.100.99',
        ])->assertStatus(429);

        // ...while the real customer keeps sending from their own IP.
        $this->auth([
            'username' => $username,
            'password' => $password,
            'client_ip' => '203.0.113.7',
        ])->assertOk()->assertJson(['ok' => true]);
    }

    public function test_wrong_password_returns_401_without_client_ip_too(): void
    {
        [$username] = $this->mintCredential();

        // Old daemons don't send client_ip - the field is optional.
        $this->auth(['username' => $username, 'password' => 'nope'])
            ->assertStatus(401)
            ->assertJson(['ok' => false]);
    }

    public function test_endpoint_requires_the_daemon_token(): void
    {
        [$username, $password] = $this->mintCredential();

        $this->auth(['username' => $username, 'password' => $password], withToken: false)
            ->assertStatus(401);
    }
}
