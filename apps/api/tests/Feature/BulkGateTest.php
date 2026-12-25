<?php

namespace Tests\Feature;

use App\Jobs\DeliverDeferredSend;
use App\Models\AccountRestriction;
use App\Models\ApiKey;
use App\Models\DeferredSend;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\SendStream;
use App\Models\User;
use App\Services\BulkGate;
use App\Services\SendCore;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Bulk guard: a blast through the API/MCP/SMTP from an unproven account goes
 * out in waves (queued, never refused); one-off mail is untouched; proven and
 * fast-lane accounts are only watched.
 */
class BulkGateTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected string $key;

    protected SesClient $ses;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        Cache::flush();

        config([
            'bulk.subject_threshold' => 5,
            'bulk.account_threshold' => 50,
            // Cumulative wave ends: 2, 8, 18.
            'marketing.staged.waves' => [2, 6, 10],
            'marketing.staged.rules' => [
                ['min_bounces' => 2, 'bounce_rate' => 0.10],
                ['min_bounces' => 2, 'bounce_rate' => 0.10],
                ['min_bounces' => 2, 'bounce_rate' => 0.10],
            ],
        ]);

        $this->ses = new class extends SesClient
        {
            public int $calls = 0;

            public bool $quotaFull = false;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                if ($this->quotaFull) {
                    throw new \Aws\Exception\AwsException('SES', new \Aws\Command('SendEmail'), ['code' => 'TooManyRequestsException', 'message' => 'Daily message quota exceeded.']);
                }
                $this->calls++;

                return 'fake-'.$this->calls;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);

        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        [, $this->key] = ApiKey::mint($this->user, 'test');
    }

    protected function send(string $subject, string $to): TestResponse
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->key)->postJson('/v1/emails', [
            'from' => 'hi@example.com', 'to' => [$to], 'subject' => $subject, 'text' => 'Hello',
        ])->assertStatus(202);
    }

    /** $n sends with one subject; returns their statuses in order. */
    protected function blast(int $n, string $subject = 'Big sale today', int $offset = 0): array
    {
        $statuses = [];
        for ($i = $offset + 1; $i <= $offset + $n; $i++) {
            $statuses[] = $this->send($subject, "r{$i}@dest.com")->json('status');
        }

        return $statuses;
    }

    protected function settleAll(string $status = 'delivered', array $extra = []): void
    {
        SendLog::where('user_id', $this->user->id)->where('status', 'accepted')->update(['status' => $status] + $extra);
    }

    protected function deliverQueued(): array
    {
        return DeferredSend::orderBy('id')->get()->map(fn ($d) => app(SendCore::class)->deliverDeferred($d))->all();
    }

    public function test_one_off_mail_is_never_staged(): void
    {
        $this->assertSame(array_fill(0, 4, 'accepted'), $this->blast(4));
        $this->assertSame(0, SendStream::count());
    }

    public function test_a_blast_is_queued_after_the_threshold_and_alerts(): void
    {
        $statuses = $this->blast(7);

        // 4 went before it was noticed; from the 5th on they wait for wave results.
        $this->assertSame(['accepted', 'accepted', 'accepted', 'accepted', 'queued', 'queued', 'queued'], $statuses);
        $stream = SendStream::sole();
        $this->assertSame('staged', $stream->status);
        $this->assertSame('Big sale today', $stream->subject_sample);
        $this->assertSame(3, DeferredSend::count());
        $this->assertSame($stream->id, DeferredSend::first()->payload['bulk_stream']);
        Queue::assertPushed(DeliverDeferredSend::class, 3);
        $this->assertSame(4, $this->ses->calls);
        $this->assertDatabaseHas('security_events', ['event' => 'send.bulk_detected', 'user_id' => $this->user->id]);
    }

    public function test_digits_do_not_split_a_blast_and_other_subjects_still_go(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->send("Your order {$i}0{$i} is on its way", "r{$i}@dest.com");
        }
        $this->assertSame(1, SendStream::count());

        // A different message from the same account is not part of it.
        $this->assertSame('accepted', $this->send('Reset your password', 'other@dest.com')->json('status'));
    }

    public function test_a_clean_wave_releases_the_next_one(): void
    {
        $this->blast(7);
        $this->settleAll();

        // Still inside the minimum wait: nothing moves.
        $this->assertSame([120, 120, 120], array_map(fn ($w) => $w > 0 ? 120 : $w, $this->deliverQueued()));
        $this->assertSame(4, $this->ses->calls);

        $this->travel(3)->minutes();
        // Wave 2 ends at 8: room for the three queued.
        $this->assertSame([null, null, null], $this->deliverQueued());
        $this->assertSame(7, $this->ses->calls);
        $this->assertSame(0, DeferredSend::count());
        $this->assertSame(0, SendLog::where('user_id', $this->user->id)->where('status', 'queued')->count());
    }

    public function test_a_full_region_does_not_use_up_the_waves(): void
    {
        $this->blast(7);
        $this->settleAll();
        $this->travel(3)->minutes();
        $this->ses->quotaFull = true;

        // The first is refused by SES, the rest by the region hold; every
        // round would otherwise count three more as sent.
        for ($round = 0; $round < 4; $round++) {
            $this->assertSame([300, 300, 300], $this->deliverQueued());
            $this->assertSame(4, SendStream::sole()->sent);
            $this->travel(6)->minutes();
        }
        $this->assertSame(1, SendStream::sole()->stage);

        // A new send of the blast, let go by the gate, stays tied to it.
        $this->assertSame(['queued'], $this->blast(1, offset: 7));
        $this->assertSame(4, SendStream::sole()->sent);
        $this->assertSame(SendStream::sole()->id, DeferredSend::latest('id')->first()->payload['bulk_stream']);

        $this->ses->quotaFull = false;
        $this->travel(6)->minutes();
        $this->assertSame([null, null, null, null], $this->deliverQueued());
        $this->assertSame([8, 8], [$this->ses->calls, SendStream::sole()->sent]);
    }

    public function test_giving_back_reopens_a_wave_marked_complete(): void
    {
        $stream = SendStream::create(['user_id' => $this->user->id, 'status' => 'staged', 'stage' => 1, 'sent' => 8, 'stage_completed_at' => now(), 'started_at' => now(), 'last_seen_at' => now()]);

        app(BulkGate::class)->giveBack($stream->id, 1);

        $this->assertSame(7, $stream->fresh()->sent);
        $this->assertNull($stream->fresh()->stage_completed_at);
    }

    public function test_a_dirty_wave_holds_the_stream_and_opens_a_review(): void
    {
        $this->blast(7);
        $this->settleAll('bounced', ['bounce_type' => 'Permanent']);
        $this->travel(3)->minutes();

        $this->assertSame([300, 300, 300], $this->deliverQueued());
        $this->assertSame(4, $this->ses->calls);

        $stream = SendStream::sole();
        $this->assertSame('held', $stream->status);
        $this->assertStringContainsString('Hard-bounce rate', $stream->reason);
        $this->assertSame(1, AccountRestriction::where('user_id', $this->user->id)->where('type', AccountRestriction::REVIEW)->count());
        // Held, not paused: the rest of the account's mail still goes.
        $this->assertSame('accepted', $this->send('Reset your password', 'other@dest.com')->json('status'));
    }

    public function test_superadmin_release_and_cancel(): void
    {
        $this->blast(7);
        $stream = SendStream::sole();
        $operator = User::factory()->create(['is_superadmin' => true]);
        Sanctum::actingAs($operator);

        $this->getJson('/api/superadmin/send-streams?status=active')->assertOk()
            ->assertJsonPath('data.0.id', $stream->id)
            ->assertJsonPath('data.0.queued', 3);

        $this->postJson("/api/superadmin/send-streams/{$stream->id}/cancel")->assertOk()->assertJsonPath('data.cancelled', 3);
        $this->assertSame(0, DeferredSend::count());
        $this->assertSame(3, SendLog::where('user_id', $this->user->id)->where('status', 'rejected')->where('error', 'like', 'bulk_cancelled%')->count());
        $this->postJson("/api/superadmin/send-streams/{$stream->id}/release")->assertStatus(409);

        // A new blast later opens a new stream; release lets it all through.
        Cache::flush();
        $this->blast(7, 'Second sale', 100);
        $second = SendStream::latest('id')->first();
        Sanctum::actingAs($operator);
        $this->postJson("/api/superadmin/send-streams/{$second->id}/release")->assertOk()->assertJsonPath('data.status', 'released');
        $this->assertSame([null, null, null], $this->deliverQueued());
    }

    public function test_fast_lane_and_proven_accounts_are_not_staged(): void
    {
        Cache::put("bulk:proven:{$this->user->id}", true, 3600);
        $this->assertSame(array_fill(0, 7, 'accepted'), $this->blast(7));
        $this->assertSame(0, SendStream::count());

        // ... but the sweep still sees the blast and alerts (watch only).
        $this->artisan('sends:bulk-watch')->assertSuccessful();
        $stream = SendStream::sole();
        $this->assertSame('watch', $stream->status);

        // Quiet for the idle window: over.
        $this->travel(31)->minutes();
        $this->artisan('sends:bulk-watch')->assertSuccessful();
        $this->assertSame('ended', $stream->fresh()->status);
    }

    public function test_the_sweep_stages_an_unproven_blast_the_door_missed(): void
    {
        config(['bulk.enabled' => false]);
        $this->blast(6);
        config(['bulk.enabled' => true]);

        $this->artisan('sends:bulk-watch')->assertSuccessful();

        $this->assertSame('staged', SendStream::sole()->status);
        $this->assertSame('queued', $this->send('Big sale today', 'late@dest.com')->json('status'));
    }

    public function test_the_subject_of_raw_smtp_mail_is_read_from_its_headers(): void
    {
        $raw = "From: a@example.com\r\nSubject: =?UTF-8?B?SGVsbG8gd29ybGQ=?=\r\nTo: b@dest.com\r\n\r\nSubject: not this";

        $this->assertSame('Hello world', BulkGate::subjectOf(['raw' => $raw]));
        $this->assertSame(BulkGate::fingerprint('Code 1234'), BulkGate::fingerprint('code   98'));
    }

    public function test_parked_mail_keeps_its_stream_alive_so_the_sweep_cannot_let_it_out(): void
    {
        $this->blast(7);
        $stream = SendStream::sole();

        // The customer stops sending; only the parked mail keeps asking.
        $this->travel(25)->minutes();
        $this->deliverQueued();
        $this->travel(25)->minutes();
        $this->deliverQueued();
        $this->artisan('sends:bulk-watch')->assertSuccessful();

        $this->assertNotSame('ended', $stream->fresh()->status);
    }
}
