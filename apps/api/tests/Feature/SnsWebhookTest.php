<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\User;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H3 - a valid AWS signature only proves *some* AWS account sent the message,
 * not that it came from our SES topic. Events for a foreign TopicArn must be
 * rejected so an attacker can't publish forged bounce/complaint events that
 * suppress arbitrary recipients.
 */
class SnsWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected string $topic = 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events';

    protected WebhookDispatcher $spy;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            // Signature verification is exercised separately; here we test the
            // TopicArn gate in isolation.
            'services.sns.verify_signature' => false,
            'services.sns.topic_arn' => $this->topic,
        ]);

        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = ['event' => $event, 'data' => $data, 'dedupe' => $dedupe];
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);
    }

    /** A user who sent msg-1, so a notification can be attributed. */
    protected function sentLog(): SendLog
    {
        $user = User::factory()->create();

        return $user->sendLogs()->create([
            'ses_message_id' => 'msg-1',
            'from_address' => 'hi@example.com',
            'to_address' => 'bounced@gmail.com',
            'status' => 'accepted',
        ]);
    }

    protected function notification(string $type, array $body): array
    {
        return [
            'Type' => 'Notification',
            'TopicArn' => $this->topic,
            'Message' => json_encode(['notificationType' => $type, 'mail' => ['messageId' => 'msg-1']] + $body),
        ];
    }

    protected function eventsOfType(string $type): array
    {
        return array_values(array_filter($this->spy->events, fn ($e) => $e['event'] === $type));
    }

    protected function bounceNotification(string $topicArn, string $address): array
    {
        return [
            'Type' => 'Notification',
            'TopicArn' => $topicArn,
            'Message' => json_encode([
                'notificationType' => 'Bounce',
                'mail' => ['messageId' => 'msg-1'],
                'bounce' => [
                    'bouncedRecipients' => [['emailAddress' => $address, 'diagnosticCode' => 'smtp; 550']],
                ],
            ]),
        ];
    }

    public function test_notification_from_a_foreign_topic_is_rejected(): void
    {
        $foreign = 'arn:aws:sns:ap-southeast-1:999999999999:attacker-topic';

        $this->postJson('/api/webhooks/sns', $this->bounceNotification($foreign, 'victim@gmail.com'))
            ->assertStatus(403);

        $this->assertDatabaseMissing('suppressions', ['address' => 'victim@gmail.com']);
    }

    public function test_notification_from_our_topic_is_processed(): void
    {
        $this->postJson('/api/webhooks/sns', $this->bounceNotification($this->topic, 'bounced@gmail.com'))
            ->assertOk();

        $this->assertDatabaseHas('suppressions', ['address' => 'bounced@gmail.com']);
    }

    public function test_a_bounce_emits_email_bounced_with_detail_and_one_suppression_created(): void
    {
        $log = $this->sentLog();
        $bounce = $this->notification('Bounce', ['bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
            'timestamp' => '2026-09-06T01:02:03.000Z',
            'bouncedRecipients' => [['emailAddress' => 'bounced@gmail.com', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
        ]]);

        $this->postJson('/api/webhooks/sns', $bounce)->assertOk();
        // SNS is at-least-once: the same notification again.
        $this->postJson('/api/webhooks/sns', $bounce)->assertOk();

        $bounced = $this->eventsOfType('email.bounced');
        $this->assertCount(2, $bounced);
        $this->assertSame($log->id, $bounced[0]['data']['id']);
        $this->assertSame('bounced', $bounced[0]['data']['status']);
        $this->assertSame([
            'type' => 'Permanent',
            'sub_type' => 'General',
            'diagnostic_code' => 'smtp; 550 5.1.1 user unknown',
            'recipient' => 'bounced@gmail.com',
            'timestamp' => '2026-09-06T01:02:03.000Z',
        ], $bounced[0]['data']['bounce']);
        $this->assertSame("email.bounced:{$log->id}:bounced@gmail.com", $bounced[0]['dedupe']);
        $this->assertArrayNotHasKey('user_id', $bounced[0]['data']);

        $created = $this->eventsOfType('suppression.created');
        $this->assertCount(1, $created);
        $this->assertSame('bounced@gmail.com', $created[0]['data']['address']);
        $this->assertSame('bounce', $created[0]['data']['reason']);
    }

    public function test_a_complaint_emits_email_complained_with_the_feedback_type(): void
    {
        $this->sentLog();

        $this->postJson('/api/webhooks/sns', $this->notification('Complaint', ['complaint' => [
            'complaintFeedbackType' => 'abuse',
            'timestamp' => '2026-09-06T01:02:03.000Z',
            'complainedRecipients' => [['emailAddress' => 'bounced@gmail.com']],
        ]]))->assertOk();

        $complained = $this->eventsOfType('email.complained');
        $this->assertCount(1, $complained);
        $this->assertSame(['feedback_type' => 'abuse', 'recipient' => 'bounced@gmail.com', 'timestamp' => '2026-09-06T01:02:03.000Z'], $complained[0]['data']['complaint']);
        $this->assertDatabaseHas('suppressions', ['address' => 'bounced@gmail.com', 'reason' => 'complaint', 'detail' => 'abuse']);
    }

    public function test_two_delivery_notifications_emit_one_email_delivered(): void
    {
        $log = $this->sentLog();
        $delivery = $this->notification('Delivery', ['delivery' => [
            'timestamp' => '2026-09-06T01:02:03.000Z',
            'smtpResponse' => '250 2.0.0 OK',
            'recipients' => ['bounced@gmail.com'],
        ]]);

        $this->postJson('/api/webhooks/sns', $delivery)->assertOk();
        $this->postJson('/api/webhooks/sns', $delivery)->assertOk();

        $delivered = $this->eventsOfType('email.delivered');
        $this->assertCount(1, $delivered);
        $this->assertSame('delivered', $log->fresh()->status);
        $this->assertSame('delivered', $delivered[0]['data']['status']);
        $this->assertSame('250 2.0.0 OK', $delivered[0]['data']['delivery']['smtp_response']);
        $this->assertSame(['bounced@gmail.com'], $delivered[0]['data']['delivery']['recipients']);
    }

    public function test_an_unattributed_bounce_emits_nothing(): void
    {
        $this->postJson('/api/webhooks/sns', $this->bounceNotification($this->topic, 'nobody@gmail.com'))->assertOk();

        $this->assertSame([], $this->spy->events);
        $this->assertDatabaseHas('suppressions', ['address' => 'nobody@gmail.com', 'user_id' => null]);
    }
}
