<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SmtpCredential;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The SMTP daemon forwards the client's From: display name as from_name; it
 * must survive the relay endpoint through to the SES From: header. Without it
 * Gmail falls back to the address local part ("info" instead of "Run Event").
 */
class SmtpRelayFromNameTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $fakeSes;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.smtp_daemon_token' => 'test-daemon-token']);

        $this->fakeSes = new class extends SesClient
        {
            public ?string $sentFrom = null;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sentFrom = $from;

                return 'fake-message-id';
            }
        };
        $this->app->instance(SesClient::class, $this->fakeSes);
    }

    protected function relay(array $payload)
    {
        return $this->postJson('/api/internal/smtp/relay', $payload, [
            'X-Daemon-Token' => 'test-daemon-token',
        ]);
    }

    protected function mintVerifiedCredential(): string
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
        [$cred] = SmtpCredential::mint($user);

        return $cred->username;
    }

    public function test_from_name_reaches_ses(): void
    {
        $username = $this->mintVerifiedCredential();

        $this->relay([
            'username' => $username,
            'from' => 'info@news.acme-events.com',
            'from_name' => 'Run Event',
            'to' => ['user@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ])->assertStatus(202);

        $this->assertSame('"Run Event" <info@news.acme-events.com>', $this->fakeSes->sentFrom);
    }

    public function test_relay_without_from_name_still_works(): void
    {
        // Old daemon payloads (deploy overlap) must stay valid.
        $username = $this->mintVerifiedCredential();

        $this->relay([
            'username' => $username,
            'from' => 'info@news.acme-events.com',
            'to' => ['user@dest.com'],
            'subject' => 'Hi',
            'text' => 'Hi',
        ])->assertStatus(202);

        $this->assertSame('info@news.acme-events.com', $this->fakeSes->sentFrom);
    }
}
