<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\User;
use App\Services\SesClient;
use App\Services\SuppressionService;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A Transient (soft) bounce - full mailbox, expired message - must not
 * suppress the address or count against reputation; a Permanent one must
 * keep doing both. 37 of the first 59 production suppressions were Gmail
 * "inbox full", blocking real people forever.
 */
class SoftBounceTest extends TestCase
{
    use RefreshDatabase;

    protected string $topic = 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events';

    protected $spy;

    protected $ses;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sns.verify_signature' => false, 'services.sns.topic_arn' => $this->topic]);

        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = ['event' => $event, 'data' => $data];
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);

        $this->ses = new class extends SesClient
        {
            public array $suppressed = [];

            public array $released = [];

            public function __construct() {}

            public function suppress(string $address, string $reason, ?string $tenantName = null): bool
            {
                $this->suppressed[] = $address;

                return true;
            }

            public array $refuse = [];

            public function unsuppress(string $address, ?string $tenantName = null): bool
            {
                if (in_array($address, $this->refuse, true)) {
                    return false;
                }
                $this->released[] = $address;

                return true;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);
    }

    protected function sentLog(?User $user = null): SendLog
    {
        $user ??= User::factory()->create();

        return $user->sendLogs()->create([
            'ses_message_id' => 'msg-1',
            'from_address' => 'hi@example.com',
            'to_address' => 'full@gmail.com',
            'status' => 'accepted',
        ]);
    }

    protected function bounce(array $bounce): void
    {
        $this->postJson('/api/webhooks/sns', [
            'Type' => 'Notification',
            'TopicArn' => $this->topic,
            'Message' => json_encode([
                'notificationType' => 'Bounce',
                'mail' => ['messageId' => 'msg-1'],
                'bounce' => $bounce + [
                    'bouncedRecipients' => [['emailAddress' => 'full@gmail.com', 'diagnosticCode' => 'smtp; 452 4.2.2 mailbox full']],
                ],
            ]),
        ])->assertOk();
    }

    protected function events(string $type): array
    {
        return array_values(array_filter($this->spy->events, fn ($e) => $e['event'] === $type));
    }

    public function test_a_transient_bounce_marks_the_message_bounced_but_suppresses_nothing(): void
    {
        $log = $this->sentLog();

        $this->bounce(['bounceType' => 'Transient', 'bounceSubType' => 'MailboxFull']);

        $log->refresh();
        $this->assertSame('bounced', $log->status);
        $this->assertSame('Transient', $log->bounce_type);

        $this->assertDatabaseMissing('suppressions', ['address' => 'full@gmail.com']);
        $this->assertSame([], $this->ses->suppressed);

        $bounced = $this->events('email.bounced');
        $this->assertCount(1, $bounced);
        $this->assertSame('Transient', $bounced[0]['data']['bounce']['type']);
        $this->assertSame('MailboxFull', $bounced[0]['data']['bounce']['sub_type']);
        $this->assertCount(0, $this->events('suppression.created'));
    }

    public function test_a_permanent_bounce_still_suppresses_and_stamps_the_type(): void
    {
        $log = $this->sentLog();

        $this->bounce(['bounceType' => 'Permanent', 'bounceSubType' => 'General']);

        $this->assertSame('Permanent', $log->fresh()->bounce_type);
        $this->assertDatabaseHas('suppressions', ['user_id' => $log->user_id, 'address' => 'full@gmail.com', 'reason' => 'bounce']);
        $this->assertSame(['full@gmail.com'], $this->ses->suppressed);
        $this->assertCount(1, $this->events('suppression.created'));
    }

    public function test_a_later_milder_event_never_downgrades_the_message(): void
    {
        // One message, several recipients: SES reports each on its own.
        $log = $this->sentLog();
        $other = fn (string $type, string $sub) => $this->postJson('/api/webhooks/sns', [
            'Type' => 'Notification', 'TopicArn' => $this->topic,
            'Message' => json_encode([
                'notificationType' => 'Bounce', 'mail' => ['messageId' => 'msg-1'],
                'bounce' => ['bounceType' => $type, 'bounceSubType' => $sub,
                    'bouncedRecipients' => [['emailAddress' => 'other@gmail.com']]],
            ]),
        ])->assertOk();

        $this->postJson('/api/webhooks/sns', [
            'Type' => 'Notification', 'TopicArn' => $this->topic,
            'Message' => json_encode([
                'notificationType' => 'Complaint', 'mail' => ['messageId' => 'msg-1'],
                'complaint' => ['complainedRecipients' => [['emailAddress' => 'full@gmail.com']]],
            ]),
        ])->assertOk();
        $this->assertSame('complained', $log->fresh()->status);

        $other('Transient', 'MailboxFull');
        $other('Permanent', 'General');
        $this->assertSame('complained', $log->fresh()->status, 'a bounce after a complaint must not hide it');

        // Hard bounce, then a soft one: stays a hard bounce for the kill switch.
        $log->update(['status' => 'bounced', 'bounce_type' => 'Permanent', 'bounce_sub_type' => 'General']);
        $other('Transient', 'MailboxFull');
        $this->assertSame('Permanent', $log->fresh()->bounce_type);
        $this->assertSame(1, SendLog::hardBounced()->count());

        // A soft bounce CAN be upgraded to a hard one.
        $log->update(['status' => 'bounced', 'bounce_type' => 'Transient', 'bounce_sub_type' => 'MailboxFull']);
        $other('Permanent', 'General');
        $this->assertSame('Permanent', $log->fresh()->bounce_type);
    }

    public function test_an_untyped_bounce_is_treated_as_permanent(): void
    {
        $log = $this->sentLog();

        $this->bounce([]);

        $this->assertNull($log->fresh()->bounce_type);
        $this->assertDatabaseHas('suppressions', ['address' => 'full@gmail.com']);
    }

    public function test_soft_bounces_do_not_count_toward_the_reputation_kill_switch(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = ['ses_message_id' => "m-{$i}", 'from_address' => 'a@example.com', 'to_address' => "r{$i}@example.com", 'status' => 'delivered'];
        }
        $user->sendLogs()->createMany($rows);
        // 4 of 60 = 6.7%, over the 4% limit if they counted.
        $user->sendLogs()->limit(4)->get()->each->update(['status' => 'bounced', 'bounce_type' => 'Transient']);

        app(SuppressionService::class)->evaluateReputation($user);
        $this->assertFalse($user->fresh()->is_paused, 'soft bounces paused the account');
        $this->assertNull($user->openReview(), 'soft bounces opened a review');

        $user->sendLogs()->where('status', 'bounced')->update(['bounce_type' => 'Permanent']);
        app(SuppressionService::class)->evaluateReputation($user);
        $this->assertNotNull($user->openReview(), 'hard bounces must still open a review');
    }

    public function test_reputation_readers_exclude_soft_bounces_but_legacy_rows_count(): void
    {
        $user = User::factory()->create();
        $rows = [];
        for ($i = 0; $i < 8; $i++) {
            $rows[] = ['ses_message_id' => "m-{$i}", 'from_address' => 'a@example.com', 'to_address' => "r{$i}@example.com", 'status' => 'delivered'];
        }
        $rows[] = ['ses_message_id' => 'soft', 'from_address' => 'a@example.com', 'to_address' => 'soft@example.com', 'status' => 'bounced', 'bounce_type' => 'Transient'];
        $rows[] = ['ses_message_id' => 'legacy', 'from_address' => 'a@example.com', 'to_address' => 'legacy@example.com', 'status' => 'bounced', 'bounce_type' => null];
        $user->sendLogs()->createMany($rows);

        $this->assertSame(1, $user->sendLogs()->hardBounced()->count());

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson("/api/superadmin/users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('data.reputation.total', 10)
            ->assertJsonPath('data.reputation.bounce_rate', 0.1);
    }

    public function test_removing_a_suppression_also_clears_it_at_ses(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['ses_tenant_at' => now(), 'ses_suppression_scope' => 'TENANT'])->save();
        Sanctum::actingAs($user);
        $s = $user->suppressions()->create(['address' => 'gone@example.com', 'reason' => 'bounce', 'detail' => 'smtp; 550 5.1.1']);

        $this->deleteJson("/api/suppressions/{$s->id}")->assertOk();

        $this->assertSame(['gone@example.com'], $this->ses->released);
    }

    public function test_an_account_without_its_own_list_cannot_empty_the_shared_one(): void
    {
        // Add-then-delete must not become a way to strip any address off the
        // SES account list.
        $user = User::factory()->create(); // no tenant yet
        Sanctum::actingAs($user);
        $s = $user->suppressions()->create(['address' => 'victim@example.com', 'reason' => 'manual']);

        $this->deleteJson("/api/suppressions/{$s->id}")->assertOk();

        $this->assertSame([], $this->ses->released);
        $this->assertDatabaseMissing('suppressions', ['id' => $s->id]);
    }
}
