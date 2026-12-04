<?php

namespace Tests\Feature;

use App\Models\BroadcastRecipient;
use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SnsComplaintUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    protected SuppressionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $fake = new class extends SesClient
        {
            public function __construct() {}

            public function suppress(string $address, string $reason, ?string $tenantName = null): bool
            {
                return true;
            }
        };
        $this->service = new SuppressionService($fake);
    }

    /** A user with a sent broadcast recipient linked to a send log. */
    protected function broadcastRecipient(): BroadcastRecipient
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
        $contact = $user->contacts()->create(['email' => 'ali@dest.com']);
        $broadcast = $user->broadcasts()->create(['subject' => 'Promo', 'status' => 'sent']);
        $log = $user->sendLogs()->create([
            'domain_id' => $domain->id,
            'ses_message_id' => 'msg-1',
            'from_address' => 'news@example.com',
            'to_address' => 'ali@dest.com',
            'channel' => 'broadcast',
            'status' => 'accepted',
        ]);

        return $broadcast->recipients()->create([
            'contact_id' => $contact->id,
            'email' => 'ali@dest.com',
            'status' => 'sent',
            'send_log_id' => $log->id,
        ]);
    }

    public function test_complaint_on_broadcast_unsubscribes_the_contact(): void
    {
        $recipient = $this->broadcastRecipient();

        $this->service->record('ali@dest.com', 'complaint', 'msg-1');

        // Both effects: suppression (blocks everything) AND contact unsubscribe.
        $this->assertDatabaseHas('suppressions', ['address' => 'ali@dest.com', 'reason' => 'complaint']);
        $this->assertNotNull($recipient->contact->fresh()->unsubscribed_at);
        $this->assertSame('complained', $recipient->sendLog->fresh()->status);
    }

    public function test_bounce_on_broadcast_suppresses_without_unsubscribing(): void
    {
        $recipient = $this->broadcastRecipient();

        $this->service->record('ali@dest.com', 'bounce', 'msg-1');

        $this->assertDatabaseHas('suppressions', ['address' => 'ali@dest.com', 'reason' => 'bounce']);
        // The contact keeps its subscribed state - suppression already blocks sends.
        $this->assertNull($recipient->contact->fresh()->unsubscribed_at);
        $this->assertSame('bounced', $recipient->sendLog->fresh()->status);
    }

    public function test_complaint_on_transactional_message_is_unchanged(): void
    {
        $user = User::factory()->create();
        $contact = $user->contacts()->create(['email' => 'ali@dest.com']);
        $user->sendLogs()->create([
            'ses_message_id' => 'msg-tx',
            'from_address' => 'app@example.com',
            'to_address' => 'ali@dest.com',
            'channel' => 'api',
            'status' => 'accepted',
        ]);

        $this->service->record('ali@dest.com', 'complaint', 'msg-tx');

        // No broadcast recipient row => the marketing state is untouched.
        $this->assertDatabaseHas('suppressions', ['address' => 'ali@dest.com']);
        $this->assertNull($contact->fresh()->unsubscribed_at);
    }
}
