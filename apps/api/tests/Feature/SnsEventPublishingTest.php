<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\SendLogEvent;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\SesClient;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Configuration-set event publishing (`eventType` records) through the SNS
 * endpoint: delayed/delivered transitions, opens and clicks, rejects, bounce
 * sub types, and idempotency under SNS redelivery and under the identity
 * notification + configuration-set duplicate of one Delivery.
 */
class SnsEventPublishingTest extends TestCase
{
    use RefreshDatabase;

    protected string $topic = 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events';

    protected $spy;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sns.verify_signature' => false, 'services.sns.topic_arn' => $this->topic]);
        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = ['event' => $event, 'data' => $data, 'dedupe' => $dedupe];
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function suppress(string $address, string $reason, ?string $tenantName = null): bool
            {
                return true;
            }
        });
    }

    protected function sentLog(string $status = 'accepted'): SendLog
    {
        return User::factory()->create()->sendLogs()->create([
            'ses_message_id' => 'msg-1',
            'from_address' => 'hi@example.com',
            'to_address' => 'user@gmail.com',
            'status' => $status,
        ]);
    }

    /** A configuration-set event record (eventType), or an identity notification when $identity. */
    protected function publish(string $type, array $body, bool $identity = false): void
    {
        $this->postJson('/api/webhooks/sns', [
            'Type' => 'Notification',
            'TopicArn' => $this->topic,
            'Message' => json_encode([($identity ? 'notificationType' : 'eventType') => $type, 'mail' => ['messageId' => 'msg-1', 'tags' => ['ses:from-domain' => ['example.com']]]] + $body),
        ])->assertOk();
    }

    protected function events(string $type): array
    {
        return array_values(array_filter($this->spy->events, fn ($e) => $e['event'] === $type));
    }

    public function test_a_delay_moves_the_row_to_delayed_and_a_delivery_settles_it(): void
    {
        $log = $this->sentLog();
        $delay = ['deliveryDelay' => [
            'delayType' => 'MailboxFull',
            'expirationTime' => '2026-09-11T02:00:00.000Z',
            'timestamp' => '2026-09-10T12:00:00.000Z',
            'delayedRecipients' => [['emailAddress' => 'user@gmail.com', 'status' => '4.2.2', 'diagnosticCode' => 'smtp; 452 4.2.2 mailbox full']],
        ]];

        $this->publish('DeliveryDelay', $delay);
        $this->publish('DeliveryDelay', $delay); // SNS at-least-once

        $this->assertSame('delayed', $log->fresh()->status);
        $this->assertSame('Recipient inbox full (4.2.2)', $log->fresh()->status_reason);
        $this->assertSame(1, SendLogEvent::where('send_log_id', $log->id)->where('type', 'delayed')->count());
        $delayed = $this->events('email.delivery_delayed');
        $this->assertCount(1, $delayed);
        $this->assertSame('delayed', $delayed[0]['data']['status']);
        $this->assertSame('MailboxFull', $delayed[0]['data']['delay']['type']);
        $this->assertSame('2026-09-11T02:00:00.000Z', $delayed[0]['data']['delay']['expires_at']);
        $this->assertSame([['address' => 'user@gmail.com', 'status' => '4.2.2', 'diagnostic_code' => 'smtp; 452 4.2.2 mailbox full']], $delayed[0]['data']['delay']['recipients']);
        $this->assertArrayNotHasKey('user_id', $delayed[0]['data']);

        // A later delay event (new timestamp) is a new timeline row + webhook; status stays delayed.
        $this->publish('DeliveryDelay', ['deliveryDelay' => ['delayType' => 'General', 'timestamp' => '2026-09-10T13:00:00.000Z', 'delayedRecipients' => [['emailAddress' => 'user@gmail.com']]]]);
        $this->assertCount(2, $this->events('email.delivery_delayed'));
        $this->assertSame('Temporary delivery problem, retrying', $log->fresh()->status_reason, 'the latest delay wins');

        // Delivery from the configuration set, then the identity notification of the same delivery.
        $this->publish('Delivery', ['delivery' => ['timestamp' => '2026-09-10T14:00:00.000Z', 'smtpResponse' => '250 ok', 'recipients' => ['user@gmail.com']]]);
        $this->publish('Delivery', ['delivery' => ['timestamp' => '2026-09-10T14:00:00.500Z', 'smtpResponse' => '250 ok', 'recipients' => ['user@gmail.com']]], identity: true);

        $this->assertSame('delivered', $log->fresh()->status);
        $this->assertSame(1, SendLogEvent::where('send_log_id', $log->id)->where('type', 'delivered')->count());
        $this->assertCount(1, $this->events('email.delivered'));
        $this->assertSame(['delayed', 'delayed', 'delivered'], $log->events()->pluck('type')->all());
    }

    public function test_opens_and_clicks_count_once_per_distinct_event_and_emit(): void
    {
        $log = $this->sentLog('delivered');
        $open = ['open' => ['ipAddress' => '203.0.113.9', 'timestamp' => '2026-09-10T15:00:00.000Z', 'userAgent' => 'Mozilla/5.0', 'isBotEvent' => 'Unlikely']];

        $this->publish('Open', $open);
        $this->publish('Open', $open);
        $this->publish('Open', ['open' => ['ipAddress' => '203.0.113.9', 'timestamp' => '2026-09-10T16:00:00.000Z', 'userAgent' => 'Mozilla/5.0', 'isBotEvent' => 'Likely']]);
        $this->publish('Click', ['click' => ['ipAddress' => '203.0.113.9', 'timestamp' => '2026-09-10T16:05:00.000Z', 'userAgent' => 'Mozilla/5.0', 'link' => 'https://example.com/offer', 'linkTags' => ['a' => ['b']]]]);

        $fresh = $log->fresh();
        $this->assertSame(2, $fresh->open_count);
        $this->assertSame(1, $fresh->click_count);
        // Stored in app time (MYT); compare the instant, not the rendering.
        $this->assertTrue($fresh->opened_at->equalTo(Carbon::parse('2026-09-10T15:00:00.000Z')));
        $this->assertTrue($fresh->clicked_at->equalTo(Carbon::parse('2026-09-10T16:05:00.000Z')));
        $this->assertSame('delivered', $fresh->status, 'engagement never changes delivery status');

        $opened = $this->events('email.opened');
        $this->assertCount(2, $opened);
        $this->assertSame(['ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0', 'timestamp' => '2026-09-10T15:00:00.000Z', 'bot' => false], $opened[0]['data']['open']);
        $this->assertTrue($opened[1]['data']['open']['bot']);
        $this->assertSame(2, $opened[1]['data']['open_count']);

        $clicked = $this->events('email.clicked');
        $this->assertCount(1, $clicked);
        $this->assertSame('https://example.com/offer', $clicked[0]['data']['click']['link']);
        $this->assertNull($clicked[0]['data']['click']['bot']);
        $this->assertSame(['opened', 'opened', 'clicked'], $log->events()->pluck('type')->all());
        $this->assertSame('https://example.com/offer', $log->events()->where('type', 'clicked')->first()->payload['link']);
    }

    public function test_a_reject_fails_the_message_and_emits_email_failed(): void
    {
        $log = $this->sentLog();

        $this->publish('Reject', ['reject' => ['reason' => 'Bad content']]);
        $this->publish('Reject', ['reject' => ['reason' => 'Bad content']]);

        $this->assertSame('failed', $log->fresh()->status);
        $this->assertSame('content_rejected: Bad content', $log->fresh()->error);
        $this->assertCount(1, $this->events('email.failed'));
        $this->assertSame(1, SendLogEvent::where('send_log_id', $log->id)->count());
    }

    public function test_bounce_sub_type_is_stored_and_suppression_list_bounces_do_not_count_toward_reputation(): void
    {
        $log = $this->sentLog();

        $this->publish('Bounce', ['bounce' => [
            'bounceType' => 'Permanent', 'bounceSubType' => 'OnAccountSuppressionList', 'timestamp' => '2026-09-10T12:00:00.000Z',
            'bouncedRecipients' => [['emailAddress' => 'user@gmail.com', 'diagnosticCode' => 'Amazon SES did not send the message to this address because it is on the suppression list for your account.']],
        ]]);

        $fresh = $log->fresh();
        $this->assertSame('bounced', $fresh->status);
        $this->assertSame('OnAccountSuppressionList', $fresh->bounce_sub_type);
        $this->assertSame(0, SendLog::hardBounced()->count(), 'SES excludes these from its bounce rate; so do we');
        $this->assertSame(1, $log->events()->where('type', 'bounced')->count());
        $this->assertSame('OnAccountSuppressionList', $log->events()->first()->payload['sub_type']);

        $fresh->update(['bounce_sub_type' => 'General']);
        $this->assertSame(1, SendLog::hardBounced()->count());
        $fresh->update(['bounce_sub_type' => null]);
        $this->assertSame(1, SendLog::hardBounced()->count(), 'legacy rows without a sub type still count');
    }

    public function test_send_events_and_unknown_messages_change_nothing(): void
    {
        $log = $this->sentLog();

        $this->publish('Send', ['send' => []]);
        $this->publish('Subscription', ['subscription' => []]);

        $this->assertSame('accepted', $log->fresh()->status);
        $this->assertSame(0, SendLogEvent::count());
        $this->assertSame([], $this->spy->events);
    }

    public function test_the_accepted_filter_spans_delayed_and_the_new_events_are_subscribable(): void
    {
        $log = $this->sentLog('delayed');

        $this->assertContains('delayed', SendLog::SENT_STATUSES);
        $this->assertSame(1, SendLog::statusFilter('accepted')->count());
        $this->assertSame(0, SendLog::statusFilter('delivered')->count());
        $this->assertSame(1, $log->user->sendLogs()->sent()->count());

        foreach (['email.delivery_delayed', 'email.opened', 'email.clicked'] as $event) {
            $this->assertContains($event, WebhookEndpoint::EVENTS);
        }
    }
}
