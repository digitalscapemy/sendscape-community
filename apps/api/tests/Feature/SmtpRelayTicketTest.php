<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SmtpCredential;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * /internal/smtp/relay must not be usable with only the daemon token and a
 * (public) SMTP username: /auth hands out a short-lived signed ticket, and
 * /relay verifies it - always when sent, and mandatorily once
 * SMTP_RELAY_REQUIRE_TICKET is on. The daemon routes can also be pinned to
 * an allow-list of peers.
 */
class SmtpRelayTicketTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $fakeSes;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.smtp_daemon_token' => 'test-daemon-token']);
        Cache::flush();

        $this->fakeSes = new class extends SesClient
        {
            public int $sent = 0;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent++;

                return 'fake-message-id';
            }
        };
        $this->app->instance(SesClient::class, $this->fakeSes);
    }

    /** @return array{0: SmtpCredential, 1: string} */
    protected function mintVerifiedCredential(): array
    {
        $user = User::factory()->create();
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'acme-events.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        return SmtpCredential::mint($user);
    }

    protected function ticketFor(SmtpCredential $cred, string $password): string
    {
        $res = $this->postJson('/api/internal/smtp/auth', [
            'username' => $cred->username,
            'password' => $password,
        ], ['X-Daemon-Token' => 'test-daemon-token'])->assertOk();

        $this->assertIsString($res->json('ticket'));
        $this->assertGreaterThan(0, $res->json('ticket_expires_in'));

        return $res->json('ticket');
    }

    protected function relay(string $username, ?string $ticket = null, array $server = [])
    {
        $payload = [
            'username' => $username,
            'from' => 'info@acme-events.com',
            'to' => ['user@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ];
        if ($ticket !== null) {
            $payload['ticket'] = $ticket;
        }

        return $this->withServerVariables($server)->postJson('/api/internal/smtp/relay', $payload, [
            'X-Daemon-Token' => 'test-daemon-token',
        ]);
    }

    public function test_required_ticket_blocks_a_username_only_relay(): void
    {
        config(['security.smtp_relay.require_ticket' => true]);
        [$cred] = $this->mintVerifiedCredential();

        $this->relay($cred->username)->assertStatus(401)->assertJson(['error' => 'ticket_required']);
        $this->assertSame(0, $this->fakeSes->sent);
    }

    public function test_a_ticket_from_auth_lets_the_relay_through(): void
    {
        config(['security.smtp_relay.require_ticket' => true]);
        [$cred, $password] = $this->mintVerifiedCredential();

        $this->relay($cred->username, $this->ticketFor($cred, $password))->assertStatus(202);
        $this->assertSame(1, $this->fakeSes->sent);
    }

    public function test_a_ticket_for_another_credential_is_refused(): void
    {
        [$mine, $password] = $this->mintVerifiedCredential();
        [$victim] = SmtpCredential::mint(User::factory()->create());

        $this->relay($victim->username, $this->ticketFor($mine, $password))
            ->assertStatus(401)->assertJson(['error' => 'invalid_ticket']);
        $this->assertSame(0, $this->fakeSes->sent);
    }

    public function test_a_tampered_or_forged_ticket_is_refused_even_with_the_flag_off(): void
    {
        [$cred, $password] = $this->mintVerifiedCredential();
        $ticket = $this->ticketFor($cred, $password);
        [$payload, $mac] = explode('.', $ticket);

        $forged = rtrim(strtr(base64_encode(json_encode(['c' => $cred->id, 'u' => $cred->user_id, 'e' => time() + 99999])), '+/', '-_'), '=');

        $this->relay($cred->username, $forged.'.'.$mac)->assertStatus(401);
        $this->relay($cred->username, $payload.'.'.strrev($mac))->assertStatus(401);
        $this->relay($cred->username, 'garbage')->assertStatus(401);
        $this->assertSame(0, $this->fakeSes->sent);
    }

    public function test_an_expired_ticket_is_refused(): void
    {
        config(['security.smtp_relay.ticket_ttl' => 600]);
        [$cred, $password] = $this->mintVerifiedCredential();
        $ticket = $this->ticketFor($cred, $password);

        $this->travel(11)->minutes();

        $this->relay($cred->username, $ticket)->assertStatus(401)->assertJson(['error' => 'invalid_ticket']);
    }

    public function test_a_password_change_kills_outstanding_tickets(): void
    {
        [$cred, $password] = $this->mintVerifiedCredential();
        $ticket = $this->ticketFor($cred, $password);

        $cred->forceFill(['password_hash' => Hash::make('rotated-password')])->save();

        $this->relay($cred->username, $ticket)->assertStatus(401);
    }

    /** Backward compatible until the daemon forwards tickets. */
    public function test_ticketless_relay_still_works_while_the_flag_is_off(): void
    {
        config(['security.smtp_relay.require_ticket' => false]);
        [$cred] = $this->mintVerifiedCredential();

        $this->relay($cred->username)->assertStatus(202);
    }

    public function test_peer_allow_list_refuses_other_addresses(): void
    {
        config(['security.smtp_relay.daemon_allowed_ips' => ['10.11.0.0/16']]);
        [$cred, $password] = $this->mintVerifiedCredential();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson('/api/internal/smtp/auth', ['username' => $cred->username, 'password' => $password], [
                'X-Daemon-Token' => 'test-daemon-token',
            ])->assertStatus(401);

        $this->relay($cred->username, null, ['REMOTE_ADDR' => '203.0.113.9'])->assertStatus(401);
        $this->relay($cred->username, null, ['REMOTE_ADDR' => '10.11.0.20'])->assertStatus(202);
    }

    public function test_allow_list_refuses_requests_that_came_through_cloudflare(): void
    {
        config(['security.smtp_relay.daemon_allowed_ips' => ['10.11.0.20']]);
        [$cred, $password] = $this->mintVerifiedCredential();

        // nginx real_ip would have copied a forged CF-Connecting-IP into
        // REMOTE_ADDR, so the peer looks allowed - the edge header must still refuse it.
        $this->withServerVariables(['REMOTE_ADDR' => '10.11.0.20', 'HTTP_CF_CONNECTING_IP' => '10.11.0.20'])
            ->postJson('/api/internal/smtp/auth', ['username' => $cred->username, 'password' => $password], [
                'X-Daemon-Token' => 'test-daemon-token',
            ])->assertStatus(401);

        $this->withServerVariables(['REMOTE_ADDR' => '10.11.0.20', 'HTTP_CF_RAY' => 'abc123-SIN'])
            ->postJson('/api/internal/smtp/auth', ['username' => $cred->username, 'password' => $password], [
                'X-Daemon-Token' => 'test-daemon-token',
            ])->assertStatus(401);
    }

    public function test_empty_allow_list_is_off(): void
    {
        config(['security.smtp_relay.daemon_allowed_ips' => []]);
        [$cred] = $this->mintVerifiedCredential();

        $this->relay($cred->username, null, ['REMOTE_ADDR' => '203.0.113.9'])->assertStatus(202);
    }

    public function test_missing_or_wrong_daemon_token_is_refused(): void
    {
        [$cred] = $this->mintVerifiedCredential();

        $this->postJson('/api/internal/smtp/relay', ['username' => $cred->username], ['X-Daemon-Token' => 'nope'])
            ->assertStatus(401);

        config(['services.internal.smtp_daemon_token' => null]);
        $this->postJson('/api/internal/smtp/relay', ['username' => $cred->username], ['X-Daemon-Token' => ''])
            ->assertStatus(401);
    }
}
