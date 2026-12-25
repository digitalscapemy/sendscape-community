<?php

namespace Tests\Feature;

use App\Console\Commands\SendPlaneEvents;
use App\Jobs\SendBroadcastChunk;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\RegionConfig;
use App\Services\SendCore;
use App\Services\SendPlane;
use App\Services\SesClient;
use App\Support\BroadcastHtml;
use App\Support\MergeTags;
use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Broadcasts through the send plane (SQS -> Lambda -> SES): the enqueue path
 * in SendBroadcastChunk, results and events coming back, the sweeper, and the
 * template the Lambda renders.
 */
class SendPlaneTest extends TestCase
{
    use RefreshDatabase;

    protected const REGION = 'ap-southeast-1';

    protected SesClient $fakeSes;

    /** @var list<array{name: string, args: array<string, mixed>}> */
    public array $aws = [];

    /** @var array<string, callable|array<string, mixed>> per operation */
    public array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'marketing.send_delay_ms' => 0,
            'marketing.staged.enabled' => false,
            'sendplane.stacks' => [self::REGION => 'sendscape-sp-apse1'],
            'services.ses.account_id' => '669468172929',
            'services.ses.region' => self::REGION,
        ]);

        $this->fakeSes = new class extends SesClient
        {
            public array $sent = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent[] = compact('to');

                return 'direct-'.count($this->sent);
            }
        };
        $this->app->instance(SesClient::class, $this->fakeSes);

        $plane = $this->app->make(SendPlane::class);
        $plane->handler = function (CommandInterface $cmd) {
            $this->aws[] = ['name' => $cmd->getName(), 'args' => $cmd->toArray()];
            $answer = $this->answers[$cmd->getName()] ?? [];
            $answer = is_callable($answer) ? $answer($cmd->toArray()) : $answer;
            if ($answer instanceof \Throwable) {
                return Create::rejectionFor($answer);
            }
            if ($cmd->getName() === 'SendMessageBatch' && $answer === []) {
                $answer = ['Successful' => array_map(fn ($e) => ['Id' => $e['Id'], 'MessageId' => 'x', 'MD5OfMessageBody' => 'x'], $cmd['Entries']), 'Failed' => []];
            }

            return Create::promiseFor(new Result($answer));
        };
        $this->app->instance(SendPlane::class, $plane);

        app(RegionConfig::class)->save(self::REGION, ['send_mode' => 'sqs', 'max_send_rate' => 50]);
        Queue::fake();
    }

    protected function sendingBroadcast(int $contacts = 2, array $over = []): Broadcast
    {
        $user = User::factory()->create();
        Domain::create([
            'user_id' => $user->id, 'domain' => 'example.com', 'region' => self::REGION,
            'verification_status' => 'verified', 'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        $broadcast = $user->broadcasts()->create(array_merge([
            'from_address' => 'news@example.com', 'from_name' => 'Example News',
            'subject' => 'Hi {{first_name|there}}', 'html' => '<p>Hello {{first_name|friend}} from {{city}}</p>',
            'editor_mode' => 'rich', 'audience_type' => 'all',
        ], $over));
        $broadcast->forceFill(['status' => 'sending', 'domain_id' => $user->domains()->first()->id])->save();

        for ($i = 1; $i <= $contacts; $i++) {
            $c = $user->contacts()->create(['email' => "c{$i}@dest.com", 'first_name' => "Name{$i}", 'properties' => ['city' => 'KL', 'unused' => 'x']]);
            BroadcastRecipient::create(['broadcast_id' => $broadcast->id, 'contact_id' => $c->id, 'email' => $c->email, 'status' => 'pending']);
        }

        return $broadcast;
    }

    protected function runChunk(Broadcast $broadcast): void
    {
        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));
    }

    /** @return list<array<string, mixed>> message bodies handed to SQS */
    protected function enqueued(): array
    {
        return collect($this->aws)->where('name', 'SendMessageBatch')
            ->flatMap(fn ($c) => array_map(fn ($e) => json_decode($e['MessageBody'], true), $c['args']['Entries']))
            ->values()->all();
    }

    public function test_recipients_are_handed_to_the_queue_not_to_ses(): void
    {
        $broadcast = $this->sendingBroadcast(2);

        $this->runChunk($broadcast);

        $this->assertSame([], $this->fakeSes->sent);
        $this->assertSame(2, $broadcast->recipients()->where('status', 'queued')->whereNotNull('send_log_id')->count());
        $this->assertSame(2, SendLog::where('channel', 'broadcast')->where('status', 'queued')->count());

        $messages = $this->enqueued();
        $this->assertCount(2, $messages);
        $m = collect($messages)->firstWhere('to', 'c1@dest.com');
        $this->assertSame(2, $m['v']);
        $this->assertStringStartsWith("tpl/{$broadcast->id}-", $m['tpl']);
        // Only the tags the template uses travel, plus the unsubscribe link.
        $this->assertSame(['city', 'first_name', 'unsubscribe_url'], collect($m['values'])->keys()->sort()->values()->all());
        $this->assertSame('Name1', $m['values']['first_name']);
        $this->assertSame('List-Unsubscribe', $m['headers'][0]['Name']);
        $this->assertSame(SendLog::where('to_address', 'c1@dest.com')->value('id'), $m['send_log_id']);

        // The template went up once, with the merge tags still in it.
        $puts = collect($this->aws)->where('name', 'PutObject')->values();
        $this->assertCount(1, $puts);
        $this->assertSame('sendscape-sp-apse1-payload-669468172929', $puts[0]['args']['Bucket']);
        $tpl = json_decode($puts[0]['args']['Body'], true);
        $this->assertStringContainsString('{{first_name|friend}}', $tpl['html']);
        $this->assertStringContainsString('href="{{unsubscribe_url}}"', $tpl['html']);
        $this->assertSame('"Example News" <news@example.com>', $tpl['base']['FromEmailAddress']);
        $this->assertArrayNotHasKey('Destination', $tpl['base']);

        // A second chunk while results are outstanding waits, it does not finish.
        $this->runChunk($broadcast);
        $this->assertSame('sending', $broadcast->fresh()->status);
    }

    public function test_results_finish_the_broadcast(): void
    {
        $broadcast = $this->sendingBroadcast(2);
        $this->runChunk($broadcast);
        [$a, $b] = SendLog::orderBy('id')->pluck('id')->all();
        $core = app(SendCore::class);

        $this->assertSame('accepted', $core->applyPlaneResult(['send_log_id' => $a, 'status' => 'accepted', 'message_id' => 'ses-a']));
        $this->assertNull($core->applyPlaneResult(['send_log_id' => $a, 'status' => 'accepted', 'message_id' => 'ses-a', 'replay' => true]), 'a replay is a no-op');
        $this->assertSame('failed', $core->applyPlaneResult(['send_log_id' => $b, 'status' => 'failed', 'error_code' => 'MessageRejected']));

        $this->assertSame('ses-a', SendLog::find($a)->ses_message_id);
        $this->assertSame('accepted', SendLog::find($a)->status);
        $this->assertSame(SendCore::PROVIDER_ERROR_LOG, SendLog::find($b)->error);
        $this->assertSame('sent', BroadcastRecipient::where('send_log_id', $a)->value('status'));
        $this->assertSame('provider_error', BroadcastRecipient::where('send_log_id', $b)->value('error'));

        $this->runChunk($broadcast);
        $broadcast->refresh();
        $this->assertSame('sent', $broadcast->status);
        $this->assertSame(1, $broadcast->sent_count);
        $this->assertSame(1, $broadcast->failed_count);
    }

    public function test_a_used_up_daily_quota_puts_the_recipient_back_and_sends_it_later(): void
    {
        $broadcast = $this->sendingBroadcast(2);
        $this->runChunk($broadcast);
        [$first, $second] = SendLog::where('channel', 'broadcast')->orderBy('id')->pluck('id')->all();
        $core = app(SendCore::class);
        $full = ['send_log_id' => $first, 'status' => 'failed', 'error_code' => 'daily_quota'];

        $this->assertSame('requeued', $core->applyPlaneResult($full));
        $this->assertNull($core->applyPlaneResult($full), 'a duplicate result is a no-op');
        $core->applyPlaneResult(['send_log_id' => $second, 'status' => 'accepted', 'message_id' => 'm-2']);

        $this->assertSame(1, $broadcast->recipients()->where('status', 'pending')->whereNull('send_log_id')->count());
        $this->assertNull(SendLog::find($first), 'no failed row for the customer');

        // Region held: nothing more is handed over, nothing fails.
        $this->runChunk($broadcast);
        $this->assertCount(2, $this->enqueued());
        $this->assertSame('sending', $broadcast->fresh()->status);

        $this->travel(\App\Services\RegionThrottle::DAILY_FULL_SECONDS + 1)->seconds();
        $this->runChunk($broadcast);
        $this->assertCount(3, $this->enqueued());
        $new = SendLog::where('status', 'queued')->sole();
        $this->assertNotSame($first, $new->id, 'a new id: the old one is burnt in the sender\'s claims');
        $core->applyPlaneResult(['send_log_id' => $new->id, 'status' => 'accepted', 'message_id' => 'm-3']);
        $this->runChunk($broadcast);
        $this->assertSame(['sent', 2, 0], [$broadcast->fresh()->status, $broadcast->fresh()->sent_count, $broadcast->fresh()->failed_count]);
    }

    public function test_a_used_up_daily_quota_after_the_broadcast_ended_skips_the_recipient(): void
    {
        $broadcast = $this->sendingBroadcast(1);
        $this->runChunk($broadcast);
        $broadcast->forceFill(['status' => 'failed'])->save();

        app(SendCore::class)->applyPlaneResult(['send_log_id' => SendLog::sole()->id, 'status' => 'failed', 'error_code' => 'daily_quota']);

        $this->assertSame('skipped', $broadcast->recipients()->sole()->status);
    }

    public function test_a_message_sqs_did_not_take_is_never_counted_as_sent(): void
    {
        $broadcast = $this->sendingBroadcast(2);
        $this->answers['SendMessageBatch'] = fn ($args) => [
            'Successful' => [['Id' => $args['Entries'][0]['Id'], 'MessageId' => 'x', 'MD5OfMessageBody' => 'x']],
            'Failed' => [['Id' => $args['Entries'][1]['Id'], 'SenderFault' => false, 'Code' => 'InternalError']],
        ];

        $this->runChunk($broadcast);

        $this->assertSame(1, $broadcast->recipients()->where('status', 'queued')->count());
        $this->assertSame(1, $broadcast->recipients()->where('status', 'pending')->whereNull('send_log_id')->count());
        $this->assertSame(1, SendLog::count(), 'the refused message leaves no log row');
    }

    public function test_an_unreachable_queue_sends_nothing_and_retries(): void
    {
        $broadcast = $this->sendingBroadcast(2);
        $this->answers['SendMessageBatch'] = new \RuntimeException('network down');

        $this->runChunk($broadcast);

        $this->assertSame(2, $broadcast->recipients()->where('status', 'pending')->count());
        $this->assertSame(0, SendLog::count());
        $this->assertSame('sending', $broadcast->fresh()->status);
    }

    public function test_a_full_queue_holds_the_broadcast_back(): void
    {
        $broadcast = $this->sendingBroadcast(2);
        $this->answers['GetQueueAttributes'] = ['Attributes' => ['ApproximateNumberOfMessages' => '10000']];

        $this->runChunk($broadcast);

        $this->assertSame([], $this->enqueued());
        $this->assertSame(2, $broadcast->recipients()->where('status', 'pending')->count());
    }

    public function test_direct_mode_is_untouched(): void
    {
        app(RegionConfig::class)->save(self::REGION, ['send_mode' => 'direct']);
        $broadcast = $this->sendingBroadcast(2);

        $this->runChunk($broadcast);

        $this->assertCount(2, $this->fakeSes->sent);
        $this->assertSame([], $this->aws);
        $this->assertSame(2, $broadcast->recipients()->where('status', 'sent')->count());
    }

    public function test_an_event_waits_for_its_result_then_applies(): void
    {
        $broadcast = $this->sendingBroadcast(1);
        $this->runChunk($broadcast);
        $id = SendLog::value('id');
        $event = json_encode(['eventType' => 'Delivery', 'mail' => ['messageId' => 'ses-1', 'source' => '"Example News" <news@example.com>', 'destination' => ['c1@dest.com'], 'tags' => ['sl' => [(string) $id]]], 'delivery' => ['recipients' => ['c1@dest.com']]]);

        // Result not in yet: the event goes back to the queue.
        $this->answers['ReceiveMessage'] = ['Messages' => [['ReceiptHandle' => 'r1', 'Body' => $event, 'Attributes' => ['ApproximateReceiveCount' => '1']]]];
        $this->artisan('sendplane:events', ['--region' => self::REGION, '--max-time' => 1])->assertSuccessful();
        $this->assertTrue(collect($this->aws)->contains('name', 'ChangeMessageVisibility'));
        $this->assertFalse(collect($this->aws)->contains('name', 'DeleteMessageBatch'));
        $this->assertSame('queued', SendLog::find($id)->status);

        // After enough tries the event itself proves SES took the message.
        $this->aws = [];
        $this->answers['ReceiveMessage'] = ['Messages' => [['ReceiptHandle' => 'r1', 'Body' => $event, 'Attributes' => ['ApproximateReceiveCount' => '99']]]];
        $this->artisan('sendplane:events', ['--region' => self::REGION, '--max-time' => 1])->assertSuccessful();
        $this->assertSame('delivered', SendLog::find($id)->status);
        $this->assertSame('ses-1', SendLog::find($id)->ses_message_id);
        $this->assertSame('sent', BroadcastRecipient::where('send_log_id', $id)->value('status'));
        $this->assertTrue(collect($this->aws)->contains('name', 'DeleteMessageBatch'));
    }

    public function test_a_spoofed_sl_tag_cannot_touch_another_message(): void
    {
        $broadcast = $this->sendingBroadcast(1);
        $this->runChunk($broadcast);
        $id = SendLog::value('id');

        // Another customer's own send carrying `sl` = this log's id: wrong
        // sender and recipient, so the fallback never fires however often
        // the event is received.
        $event = json_encode(['eventType' => 'Bounce', 'mail' => [
            'messageId' => 'attacker-1', 'source' => 'x@attacker.test', 'destination' => ['victim@else.com'],
            'tags' => ['sl' => [(string) $id]],
        ], 'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => []]]);
        $this->answers['ReceiveMessage'] = ['Messages' => [['ReceiptHandle' => 'r1', 'Body' => $event, 'Attributes' => ['ApproximateReceiveCount' => '99']]]];

        $this->artisan('sendplane:events', ['--region' => self::REGION, '--max-time' => 1])->assertSuccessful();

        $log = SendLog::find($id);
        $this->assertSame('queued', $log->status);
        $this->assertNull($log->ses_message_id);
    }

    public function test_results_command_applies_and_deletes(): void
    {
        $broadcast = $this->sendingBroadcast(1);
        $this->runChunk($broadcast);
        $id = SendLog::value('id');
        $this->answers['ReceiveMessage'] = ['Messages' => [
            ['ReceiptHandle' => 'r1', 'Body' => json_encode(['v' => 1, 'send_log_id' => $id, 'status' => 'accepted', 'message_id' => 'ses-9'])],
            ['ReceiptHandle' => 'r2', 'Body' => 'not json'],
        ]];

        $this->artisan('sendplane:results', ['--region' => self::REGION, '--max-time' => 1])->assertSuccessful();

        $this->assertSame('accepted', SendLog::find($id)->status);
        $deleted = collect($this->aws)->where('name', 'DeleteMessageBatch')->flatMap(fn ($c) => array_column($c['args']['Entries'], 'ReceiptHandle'))->unique()->values()->all();
        $this->assertSame(['r1', 'r2'], $deleted);
    }

    public function test_sweep_fails_stuck_messages_only_when_the_queues_are_empty(): void
    {
        $broadcast = $this->sendingBroadcast(1);
        $this->runChunk($broadcast);
        $id = SendLog::value('id');
        SendLog::whereKey($id)->update(['created_at' => now()->subHour()]);

        $this->answers['GetQueueAttributes'] = ['Attributes' => ['ApproximateNumberOfMessages' => '3', 'ApproximateNumberOfMessagesNotVisible' => '0']];
        $this->artisan('sendplane:sweep')->assertSuccessful();
        $this->assertSame('queued', SendLog::find($id)->status);

        cache()->flush();
        $this->answers['GetQueueAttributes'] = ['Attributes' => ['ApproximateNumberOfMessages' => '0', 'ApproximateNumberOfMessagesNotVisible' => '0']];
        $this->artisan('sendplane:sweep')->assertSuccessful();
        $this->assertSame('failed', SendLog::find($id)->status);
        $this->assertSame('stuck', BroadcastRecipient::where('send_log_id', $id)->value('error'));
    }

    public function test_concurrency_follows_the_region_rate_within_the_account(): void
    {
        $plane = app(SendPlane::class);

        // 50/s with the default 10% reserve = 45/s bulk -> 3 instances + 1.
        $this->assertSame(4, $plane->desiredConcurrency(self::REGION));
        app(RegionConfig::class)->save(self::REGION, ['max_send_rate' => 1000]);
        $this->assertSame(46, $plane->desiredConcurrency(self::REGION));
        $this->assertSame(8, $plane->desiredConcurrency(self::REGION, accountLimit: 10));

        $this->answers['GetAccountSettings'] = ['AccountLimit' => ['ConcurrentExecutions' => 1000]];
        $this->answers['ListEventSourceMappings'] = ['EventSourceMappings' => [['UUID' => 'e7e73a16-a60b-4086-b47d-db0800f4adce', 'ScalingConfig' => ['MaximumConcurrency' => 3]]]];
        $r = $plane->syncConcurrency(self::REGION);
        $this->assertSame(['uuid' => 'e7e73a16-a60b-4086-b47d-db0800f4adce', 'from' => 3, 'to' => 46, 'account_limit' => 1000, 'changed' => true], $r);
        $update = collect($this->aws)->firstWhere('name', 'UpdateEventSourceMapping');
        $this->assertSame(46, $update['args']['ScalingConfig']['MaximumConcurrency']);
    }

    public function test_the_plane_can_only_be_switched_on_where_a_cell_exists(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        config(['sendplane.stacks' => []]);

        $this->patchJson('/api/superadmin/regions/'.self::REGION, ['send_mode' => 'sqs'])
            ->assertStatus(422)->assertJsonValidationErrors('send_mode');
    }

    /**
     * The template + values the Lambda renders must equal what a direct
     * send would have sent (the JS port has its own PHP-generated parity
     * fixtures; this pins the template half).
     */
    public function test_rendering_the_template_equals_the_direct_render(): void
    {
        $url = 'https://sendscape.ai/unsubscribe/abc123TOKEN';
        $values = ['first_name' => 'Ana <b>&', 'city' => 'K"L', 'email' => 'a@b.c', 'unsubscribe_url' => $url];
        $cases = [
            ['<p>Hi {{first_name|there}} in {{ city }}</p>', 'rich', false],
            ['<p>Hi {{first_name}}</p>', 'rich', true],
            ['<html><body>{{missing|Fallback &amp; co}} <a href="{{unsubscribe_url}}">out</a></body></html>', 'html', false],
            ['<div>{{unsubscribe_url}}</div>', 'html', true],
        ];

        foreach ($cases as [$html, $mode, $free]) {
            $direct = BroadcastHtml::finalize($html, $mode, $url, $free, $values);
            $viaTemplate = MergeTags::render(BroadcastHtml::template($html, $mode, $free), $values, escapeHtml: true);
            $this->assertSame($direct, $viaTemplate, "mode {$mode}, free ".var_export($free, true));
        }
    }

    public function test_raw_and_wrapped_event_bodies_decode(): void
    {
        $raw = ['eventType' => 'Open', 'mail' => ['messageId' => 'm']];
        $this->assertSame($raw, SendPlaneEvents::decode(json_encode($raw)));
        $this->assertSame($raw, SendPlaneEvents::decode(json_encode(['Type' => 'Notification', 'Message' => json_encode($raw)])));
        $this->assertNull(SendPlaneEvents::decode('{"hello":1}'));
    }
}
