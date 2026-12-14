<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationRunStep;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\SendStream;
use App\Models\User;
use App\Services\AutomationEngine;
use App\Services\EventIngress;
use App\Services\SesClient;
use App\Services\SesEventProcessor;
use App\Support\AutomationGraph;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Audit 2026-12-07:
 *  M10 - automation sends go through the bulk guard and a per-account daily
 *        ceiling (sendBroadcast has neither).
 *  M19 - an automation's own mail never feeds the email.opened/clicked
 *        triggers, and event enrolment has a re-entry guard.
 *  L20 - a send step claims itself before the provider call; a retry that
 *        finds the claim never sends again.
 */
class AutomationSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $ses;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->ses = new class extends SesClient
        {
            public array $sent = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent[] = compact('to', 'subject');

                return 'fake-'.count($this->sent);
            }
        };
        $this->app->instance(SesClient::class, $this->ses);

        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    protected function automation(array $steps, array $connections): Automation
    {
        $checked = AutomationGraph::check($this->user, $steps, $connections);
        $this->assertSame([], $checked['issues'], json_encode($checked['issues']));

        $a = $this->user->automations()->create(['name' => 'Flow', 'status' => 'enabled']);
        $a->saveGraph($checked['graph']);

        return $a;
    }

    protected function email(string $key, string $subject): array
    {
        return ['key' => $key, 'type' => 'send_email', 'config' => [
            'from' => 'hello@example.com', 'subject' => $subject, 'html' => '<p>Hi</p>', 'editor_mode' => 'html',
        ]];
    }

    /** trigger(event) -> send "Mail" [-> delay 1 hour]. */
    protected function sendFlow(string $event, bool $withDelay = false): Automation
    {
        $steps = [
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => $event]],
            $this->email('mail', 'Mail'),
        ];
        $connections = [['from' => 'start', 'to' => 'mail']];
        if ($withDelay) {
            $steps[] = ['key' => 'wait', 'type' => 'delay', 'config' => ['duration' => '1 hour']];
            $connections[] = ['from' => 'mail', 'to' => 'wait'];
        }

        return $this->automation($steps, $connections);
    }

    protected function event(string $event, string $email): void
    {
        app(EventIngress::class)->send($this->user, ['event' => $event, 'email' => $email]);
    }

    // ------------------------------------------------------------- M19

    protected function openOn(string $channel, string $messageId): void
    {
        $contact = Contact::firstOrCreate(['user_id' => $this->user->id, 'email' => 'reader@dest.com']);
        SendLog::create([
            'user_id' => $this->user->id, 'from_address' => 'hello@example.com', 'to_address' => $contact->email,
            'subject' => 'Earlier', 'channel' => $channel, 'status' => 'delivered', 'ses_message_id' => $messageId,
        ]);

        app(SesEventProcessor::class)->handle([
            'eventType' => 'Open',
            'mail' => ['messageId' => $messageId],
            'open' => ['timestamp' => now()->toIso8601String(), 'ipAddress' => '203.0.113.9', 'userAgent' => 'Mail'],
        ]);
    }

    public function test_an_open_on_automation_mail_does_not_trigger_an_opened_automation(): void
    {
        $this->sendFlow('sendscape:email.opened');

        $this->openOn('automation', 'msg-auto');

        $this->assertSame(0, AutomationRun::count());
        $this->assertCount(0, $this->ses->sent);
        // The open itself is still recorded.
        $this->assertSame(1, SendLog::where('ses_message_id', 'msg-auto')->value('open_count'));
    }

    public function test_an_open_on_automation_mail_still_ends_a_wait_until_opened(): void
    {
        // send -> wait for its open -> "Thanks" / "Reminder": the open on the
        // automation's own mail must resume the run, not time it out.
        $this->automation([
            ['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => 'signed.up']],
            $this->email('mail', 'Welcome'),
            ['key' => 'opened', 'type' => 'wait_for_event', 'config' => ['event_name' => 'sendscape:email.opened', 'timeout' => '3 days']],
            $this->email('thanks', 'Thanks'),
            $this->email('reminder', 'Reminder'),
        ], [
            ['from' => 'start', 'to' => 'mail'],
            ['from' => 'mail', 'to' => 'opened'],
            ['from' => 'opened', 'to' => 'thanks', 'type' => 'event_received'],
            ['from' => 'opened', 'to' => 'reminder', 'type' => 'timeout'],
        ]);
        $this->sendFlow('sendscape:email.opened'); // must NOT enrol off it

        $this->event('signed.up', 'reader@dest.com');
        $run = AutomationRun::sole();
        $this->assertSame('waiting', $run->status);

        $log = SendLog::where('channel', 'automation')->sole();
        app(SesEventProcessor::class)->handle([
            'eventType' => 'Open',
            'mail' => ['messageId' => $log->ses_message_id],
            'open' => ['timestamp' => now()->toIso8601String(), 'ipAddress' => '203.0.113.9', 'userAgent' => 'Mail'],
        ]);

        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(['Welcome', 'Thanks'], array_column($this->ses->sent, 'subject'));
        $this->assertSame(1, AutomationRun::count());
    }

    public function test_an_open_on_other_mail_still_triggers_it(): void
    {
        $this->sendFlow('sendscape:email.opened');

        $this->openOn('api', 'msg-api');

        $this->assertSame(1, AutomationRun::count());
        $this->assertSame(['Mail'], array_column($this->ses->sent, 'subject'));
    }

    public function test_one_active_run_per_contact_and_a_minimum_interval(): void
    {
        $automation = $this->sendFlow('signup', withDelay: true);

        $this->event('signup', 'amy@dest.com');
        $this->event('signup', 'amy@dest.com');

        // The first run is parked on its delay: the second event does not
        // start another one.
        $this->assertSame(1, AutomationRun::where('automation_id', $automation->id)->count());
        $this->assertCount(1, $this->ses->sent);

        // Another contact is unaffected.
        $this->event('signup', 'bob@dest.com');
        $this->assertSame(2, AutomationRun::count());

        // Finished, but inside the re-entry interval: still not again.
        AutomationRun::query()->update(['status' => 'completed']);
        $this->event('signup', 'amy@dest.com');
        $this->assertSame(2, AutomationRun::count());

        $this->travel((int) config('marketing.automation.reentry_seconds') + 1)->seconds();
        $this->event('signup', 'amy@dest.com');
        $this->assertSame(3, AutomationRun::count());
    }

    // ------------------------------------------------------------- M10

    public function test_the_daily_ceiling_parks_sends_until_the_next_day(): void
    {
        config(['marketing.automation.daily_send_cap' => 2]);
        foreach (['a', 'b', 'c'] as $who) {
            Contact::create(['user_id' => $this->user->id, 'email' => "{$who}@dest.com"]);
        }
        $this->user->forceFill(['contact_limit' => 1])->save();
        $this->assertSame(2, AutomationEngine::dailySendCap($this->user));

        $this->sendFlow('signup');
        foreach (['a', 'b', 'c'] as $who) {
            $this->event('signup', "{$who}@dest.com");
        }

        $this->assertCount(2, $this->ses->sent);
        $parked = AutomationRun::where('status', 'waiting')->sole();
        $this->assertSame('mail', $parked->current_step_key);
        $this->assertTrue($parked->wake_at->gte(now()->addDay()->startOfDay()));
        $this->assertSame(0, AutomationRunStep::where('run_id', $parked->id)->where('step_key', 'mail')->count());

        $this->travelTo(now()->addDay()->startOfDay()->addHours(2));
        $this->artisan('automations:wake')->assertSuccessful();

        $this->assertCount(3, $this->ses->sent);
        $this->assertSame('completed', $parked->fresh()->status);
        $this->assertSame(['start', 'mail'], $parked->steps()->pluck('step_key')->all());
    }

    public function test_the_ceiling_follows_the_contact_limit_and_zero_turns_it_off(): void
    {
        config(['marketing.automation.daily_send_cap' => 2000]);
        $this->user->forceFill(['contact_limit' => 25000])->save();
        $this->assertSame(25000, AutomationEngine::dailySendCap($this->user));

        config(['marketing.automation.daily_send_cap' => 0]);
        $this->assertNull(AutomationEngine::dailySendCap($this->user));
    }

    public function test_a_held_bulk_stream_parks_automation_sends(): void
    {
        SendStream::create([
            'user_id' => $this->user->id, 'fingerprint' => null, 'status' => 'held', 'stage' => 0, 'sent' => 50,
            'started_at' => now()->subMinutes(5), 'last_seen_at' => now(),
        ]);

        $this->sendFlow('signup');
        $this->event('signup', 'amy@dest.com');

        $this->assertCount(0, $this->ses->sent);
        $run = AutomationRun::sole();
        $this->assertSame('waiting', $run->status);
        $this->assertSame('mail', $run->current_step_key);

        // Released by the operator: the parked send goes on its next wake.
        SendStream::query()->update(['status' => 'passed']);
        $this->travel(301)->seconds();
        $this->artisan('automations:wake')->assertSuccessful();

        $this->assertCount(1, $this->ses->sent);
        $this->assertSame('completed', $run->fresh()->status);
    }

    // ------------------------------------------------------------- L20

    public function test_a_send_claimed_by_a_dead_attempt_is_marked_interrupted_not_resent(): void
    {
        $automation = $this->sendFlow('signup', withDelay: true);
        $contact = Contact::create(['user_id' => $this->user->id, 'email' => 'amy@dest.com']);

        // The state a worker killed mid-send leaves behind: the run still
        // `running` on the send step, with its claim row and no outcome.
        $run = AutomationRun::create([
            'user_id' => $this->user->id, 'automation_id' => $automation->id, 'version_id' => $automation->current_version_id,
            'contact_id' => $contact->id, 'status' => 'running', 'current_step_key' => 'mail',
            'context' => ['event' => [], 'wait_events' => (object) []], 'started_at' => now(),
        ]);
        AutomationRunStep::create(['run_id' => $run->id, 'step_key' => 'mail', 'type' => 'send_email', 'status' => 'sending', 'started_at' => now()]);

        app(AutomationEngine::class)->advance($run->id);

        $this->assertCount(0, $this->ses->sent);
        $step = AutomationRunStep::where('run_id', $run->id)->where('step_key', 'mail')->sole();
        $this->assertSame('interrupted', $step->status);
        $this->assertNotNull($step->completed_at);
        // The flow carries on past the send.
        $run->refresh();
        $this->assertSame('waiting', $run->status);
        $this->assertSame('wait', $run->current_step_key);
    }

    public function test_a_normal_send_leaves_one_completed_step_row(): void
    {
        $this->sendFlow('signup');
        $this->event('signup', 'amy@dest.com');

        $rows = AutomationRunStep::where('step_key', 'mail')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('completed', $rows[0]->status);
        $this->assertSame(0, AutomationRunStep::where('status', 'sending')->count());
    }
}
