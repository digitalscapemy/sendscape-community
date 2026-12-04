<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * cc/bcc, custom headers, attachments and tags through the transactional
 * pipeline, plus the webhook hook in logSend.
 */
class SendCoreRecipientsTest extends TestCase
{
    use RefreshDatabase;

    protected SendCore $core;

    protected SesClient $ses;

    protected WebhookDispatcher $spy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ses = new class extends SesClient
        {
            public array $sentTo = [];

            public array $sentOptions = [];

            public int $calls = 0;

            public bool $throw = false;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->calls++;
                if ($this->throw) {
                    throw new \RuntimeException('boom');
                }
                $this->sentTo = $to;
                $this->sentOptions = $options;

                return 'fake-message-id';
            }
        };
        $this->core = new SendCore($this->ses);

        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = ['event' => $event, 'user_id' => $user->id, 'data' => $data, 'dedupe' => $dedupe];
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);
    }

    protected function verifiedUser(array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        return $user;
    }

    protected function payload(array $over = []): array
    {
        return array_merge([
            'from' => 'hello@example.com',
            'to' => ['user@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ], $over);
    }

    protected function rejection(User $user, array $payload): SendRejected
    {
        try {
            $this->core->send($user, $payload);
        } catch (SendRejected $e) {
            return $e;
        }

        $this->fail('expected SendRejected');
    }

    public function test_cc_and_bcc_count_toward_the_recipient_cap(): void
    {
        $user = $this->verifiedUser();
        $to = array_map(fn ($i) => "t{$i}@dest.com", range(1, 30));
        $cc = array_map(fn ($i) => "c{$i}@dest.com", range(1, 20));

        $this->assertSame('accepted', $this->core->send($user, $this->payload(['to' => $to, 'cc' => $cc]))->status);

        $e = $this->rejection($user, $this->payload(['to' => $to, 'cc' => $cc, 'bcc' => ['one-too-many@dest.com']]));
        $this->assertSame('too_many_recipients', $e->reason);
    }

    public function test_a_suppressed_bcc_rejects_the_whole_message(): void
    {
        $user = $this->verifiedUser();
        Suppression::create(['user_id' => $user->id, 'address' => 'hidden@dest.com', 'reason' => 'bounce']);

        $e = $this->rejection($user, $this->payload(['bcc' => 'hidden@dest.com']));

        $this->assertSame('recipient_suppressed', $e->reason);
        $this->assertSame(0, $this->ses->calls);
        $this->assertSame('rejected', SendLog::latest('id')->first()->status);
    }

    public function test_ses_gets_three_lists_and_the_options(): void
    {
        $user = $this->verifiedUser();

        $this->core->send($user, $this->payload([
            'to' => 'Ali <a@dest.com>',
            'cc' => ['c@dest.com'],
            'bcc' => 'b@dest.com',
            'reply_to' => ['r1@example.com', 'r2@example.com'],
            'headers' => ['X-Entity-Ref-ID' => 'order-42'],
            'tags' => [['name' => 'category', 'value' => 'welcome']],
        ]));

        $this->assertSame(['a@dest.com'], $this->ses->sentTo);
        $this->assertSame(['c@dest.com'], $this->ses->sentOptions['cc']);
        $this->assertSame(['b@dest.com'], $this->ses->sentOptions['bcc']);
        $this->assertSame(['r1@example.com', 'r2@example.com'], $this->ses->sentOptions['reply_to']);
        $this->assertSame(['X-Entity-Ref-ID' => 'order-42'], $this->ses->sentOptions['headers']);
        $this->assertSame([['name' => 'category', 'value' => 'welcome']], $this->ses->sentOptions['tags']);
    }

    public function test_a_message_that_does_not_fit_the_remaining_quota_is_refused_whole(): void
    {
        $user = $this->verifiedUser();
        $user->forceFill(['daily_limit' => 3])->save();

        try {
            $this->core->send($user, $this->payload(['to' => ['a@dest.com', 'b@dest.com'], 'cc' => ['c@dest.com', 'd@dest.com']]));
            $this->fail('4 recipients must not fit a daily limit of 3');
        } catch (SendRejected $e) {
            $this->assertSame('quota_exceeded', $e->reason);
        }

        $this->assertSame(0, QuotaCounter::currentDayCount($user), 'nothing reserved');

        $this->core->send($user, $this->payload(['to' => ['a@dest.com', 'b@dest.com', 'c@dest.com']]));
        $this->assertSame(3, QuotaCounter::currentDayCount($user));
    }

    public function test_a_failed_send_hands_back_every_recipient_unit(): void
    {
        $user = $this->verifiedUser();
        $this->ses->throw = true;

        try {
            $this->core->send($user, $this->payload(['to' => ['a@dest.com'], 'bcc' => ['b@dest.com', 'c@dest.com']]));
        } catch (\Throwable) {
        }

        $this->assertSame(0, QuotaCounter::currentDayCount($user));
        $this->assertSame(0, QuotaCounter::currentMonthCount($user));
    }

    public function test_a_multi_recipient_message_costs_one_unit_per_recipient_and_logs_the_new_columns(): void
    {
        $user = $this->verifiedUser();

        $log = $this->core->send($user, $this->payload([
            'to' => ['a@dest.com', 'a2@dest.com'],
            'cc' => ['c@dest.com'],
            'bcc' => ['b@dest.com'],
            'reply_to' => 'r@example.com',
            'headers' => ['X-Ref' => 'x'],
            'tags' => [['name' => 'k', 'value' => 'v']],
            'attachments' => [['filename' => 'a.txt', 'content' => base64_encode('hello'), 'content_type' => 'text/plain']],
        ]));

        // Two To + one Cc + one Bcc = four recipients, as SES meters it.
        $this->assertSame(4, QuotaCounter::currentDayCount($user));
        $this->assertSame(4, QuotaCounter::currentMonthCount($user));
        $this->assertSame('a@dest.com', $log->to_address);
        $this->assertSame(['to' => ['a@dest.com', 'a2@dest.com'], 'cc' => ['c@dest.com'], 'bcc' => ['b@dest.com']], $log->recipients);
        $this->assertSame(['r@example.com'], $log->reply_to);
        $this->assertSame(['k' => 'v'], $log->tags);
        $this->assertSame(['X-Ref' => 'x'], $log->headers);
        $this->assertSame([['filename' => 'a.txt', 'content_type' => 'text/plain', 'size' => 5]], $log->attachments);
        $this->assertStringNotContainsString('hello', json_encode($log->attachments));
        // SES got the decoded bytes.
        $this->assertSame('hello', $this->ses->sentOptions['attachments'][0]['content']);
    }

    public function test_control_characters_in_a_header_value_are_collapsed(): void
    {
        $user = $this->verifiedUser();

        $this->core->send($user, $this->payload(['headers' => ['X-Note' => "line one\r\nBcc: evil@dest.com"]]));

        $this->assertSame(['X-Note' => 'line one Bcc: evil@dest.com'], $this->ses->sentOptions['headers']);
    }

    public function test_protected_and_malformed_header_names_are_refused_and_logged(): void
    {
        $user = $this->verifiedUser();

        foreach (['Bcc', 'List-Unsubscribe-Post', 'X-SES-CONFIGURATION-SET', 'bad name', 'X:Colon'] as $name) {
            $e = $this->rejection($user, $this->payload(['headers' => [$name => 'x']]));
            $this->assertSame('invalid_header', $e->reason, $name);
        }

        $this->assertSame(5, SendLog::where('status', 'rejected')->count());
        $this->assertSame(0, $this->ses->calls);
    }

    public function test_bad_and_oversized_attachments_are_refused(): void
    {
        $user = $this->verifiedUser();

        $e = $this->rejection($user, $this->payload(['attachments' => [['filename' => 'a.txt', 'content' => 'not base64!!']]]));
        $this->assertSame('invalid_attachment', $e->reason);

        $big = base64_encode(str_repeat('a', 6 * 1024 * 1024));
        $e = $this->rejection($user, $this->payload(['attachments' => [
            ['filename' => 'one.bin', 'content' => $big],
            ['filename' => 'two.bin', 'content' => $big],
        ]]));
        $this->assertSame('attachments_too_large', $e->reason);

        $e = $this->rejection($user, $this->payload(['attachments' => array_fill(0, 11, ['filename' => 'a.txt', 'content' => base64_encode('x')])]));
        $this->assertSame('invalid_attachment', $e->reason);
    }

    public function test_malformed_tags_are_refused(): void
    {
        $user = $this->verifiedUser();

        $e = $this->rejection($user, $this->payload(['tags' => [['name' => 'bad name!', 'value' => 'x']]]));

        $this->assertSame('invalid_tag', $e->reason);
    }

    public function test_the_hook_fires_for_accepted_and_failed_but_never_for_rejected(): void
    {
        $user = $this->verifiedUser();

        $log = $this->core->send($user, $this->payload());
        $this->assertSame(['email.sent'], array_column($this->spy->events, 'event'));
        $this->assertSame("email.sent:{$log->id}", $this->spy->events[0]['dedupe']);
        $this->assertSame($log->id, $this->spy->events[0]['data']['id']);
        $this->assertArrayNotHasKey('user_id', $this->spy->events[0]['data']);

        $this->spy->events = [];
        $this->rejection($user, $this->payload(['to' => 'not-verified@dest.com', 'from' => 'x@unverified.example']));
        $this->assertSame([], $this->spy->events);

        $this->ses->throw = true;
        $this->rejection($user, $this->payload());
        $this->assertSame(['email.failed'], array_column($this->spy->events, 'event'));
        $this->assertSame('failed', $this->spy->events[0]['data']['status']);
    }
}
