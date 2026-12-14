<?php

namespace Tests\Feature;

use App\Jobs\PrepareBroadcast;
use App\Jobs\SendBroadcastChunk;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Domain;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * What happens to a broadcast in flight when the server restarts: it carries
 * on by itself, never sends one recipient twice, and only gives up after the
 * give-up window.
 */
class BroadcastRestartTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $fakeSes;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['marketing.send_delay_ms' => 0]);
        $this->fakeSes = new class extends SesClient
        {
            public array $sent = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent[] = $to[0];

                return 'fake-'.count($this->sent);
            }
        };
        $this->app->instance(SesClient::class, $this->fakeSes);
    }

    /** A broadcast mid-send with $n pending recipients (sync queue: no waves). */
    protected function sending(int $n): Broadcast
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        $broadcast = $user->broadcasts()->create([
            'from_address' => 'news@example.com', 'subject' => 'Hi', 'html' => '<p>Hi</p>',
            'editor_mode' => 'rich', 'audience_type' => 'all',
        ]);
        $broadcast->forceFill(['status' => 'sending', 'domain_id' => $domain->id])->save();

        for ($i = 1; $i <= $n; $i++) {
            $contact = $user->contacts()->create(['email' => "r{$i}@dest.com"]);
            $broadcast->recipients()->create(['contact_id' => $contact->id, 'email' => $contact->email, 'status' => 'pending']);
        }

        return $broadcast->fresh();
    }

    protected function backdate(Broadcast $broadcast, int $minutes): void
    {
        Broadcast::whereKey($broadcast->id)->update(['updated_at' => now()->subMinutes($minutes)]);
        BroadcastRecipient::where('broadcast_id', $broadcast->id)->update(['updated_at' => now()->subMinutes($minutes)]);
    }

    public function test_a_row_cut_off_mid_send_is_failed_as_interrupted_never_resent(): void
    {
        $broadcast = $this->sending(2);
        // The state a SIGKILL between the SES call and the status write leaves.
        $broadcast->recipients()->where('email', 'r1@dest.com')->update(['status' => 'sending']);

        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        $this->assertSame(['r2@dest.com'], $this->fakeSes->sent);
        $r1 = $broadcast->recipients()->where('email', 'r1@dest.com')->first();
        $this->assertSame('failed', $r1->status);
        $this->assertSame('interrupted', $r1->error);
        $broadcast->refresh();
        $this->assertSame('sent', $broadcast->status);
        $this->assertSame(1, $broadcast->failed_count);
    }

    public function test_a_chunk_stops_at_its_time_box_and_chains_the_rest(): void
    {
        Queue::fake();
        // One send plus a 1s pause reaches the 1s box: deterministic on any DB.
        config(['marketing.send_delay_ms' => 1000, 'marketing.chunk_seconds' => 1]);
        $broadcast = $this->sending(5);

        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        $this->assertCount(1, $this->fakeSes->sent);
        $this->assertSame(4, $broadcast->recipients()->where('status', 'pending')->count());
        $this->assertSame(0, $broadcast->recipients()->where('status', 'sending')->count());
        Queue::assertPushed(SendBroadcastChunk::class, fn ($job) => $job->broadcastId === $broadcast->id
            && $job->chain === Cache::get(SendBroadcastChunk::chainKey($broadcast->id)));
        $this->assertSame('sending', $broadcast->fresh()->status);
    }

    public function test_a_job_from_a_superseded_chain_exits_without_sending(): void
    {
        $broadcast = $this->sending(1);
        Cache::forever(SendBroadcastChunk::chainKey($broadcast->id), 'new-chain');

        (new SendBroadcastChunk($broadcast->id, 'old-chain'))->handle(app(SendCore::class));

        $this->assertSame([], $this->fakeSes->sent);
        $this->assertSame('pending', $broadcast->recipients()->value('status'));
    }

    public function test_a_second_job_of_the_same_broadcast_never_runs_alongside(): void
    {
        $broadcast = $this->sending(1);
        $lock = Cache::lock("broadcast-chunk:{$broadcast->id}", 60);
        $lock->get();

        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        $this->assertSame([], $this->fakeSes->sent);
        $lock->release();
    }

    public function test_a_job_that_misses_the_lock_to_an_older_chain_comes_back_later(): void
    {
        Queue::fake();
        config(['queue.default' => 'database']);
        $broadcast = $this->sending(1);
        // restart() ran while a job of the old chain was mid-chunk.
        Cache::forever(SendBroadcastChunk::chainKey($broadcast->id), 'new-chain');
        Cache::put(SendBroadcastChunk::holderKey($broadcast->id), 'old-chain', 60);
        $lock = Cache::lock("broadcast-chunk:{$broadcast->id}", 60);
        $lock->get();

        (new SendBroadcastChunk($broadcast->id, 'new-chain'))->handle(app(SendCore::class));

        $this->assertSame([], $this->fakeSes->sent);
        Queue::assertPushed(SendBroadcastChunk::class, fn ($job) => $job->broadcastId === $broadcast->id
            && $job->chain === 'new-chain'
            && $job->delay !== null);
        $lock->release();
    }

    public function test_a_job_that_misses_the_lock_to_its_own_chain_or_when_superseded_exits(): void
    {
        Queue::fake();
        config(['queue.default' => 'database']);
        $broadcast = $this->sending(1);
        Cache::forever(SendBroadcastChunk::chainKey($broadcast->id), 'new-chain');
        Cache::put(SendBroadcastChunk::holderKey($broadcast->id), 'new-chain', 60);
        $lock = Cache::lock("broadcast-chunk:{$broadcast->id}", 60);
        $lock->get();

        // The holder carries this chain on: a second copy would double it.
        (new SendBroadcastChunk($broadcast->id, 'new-chain'))->handle(app(SendCore::class));
        // A superseded chain never comes back.
        (new SendBroadcastChunk($broadcast->id, 'old-chain'))->handle(app(SendCore::class));

        Queue::assertNothingPushed();
        $lock->release();
    }

    public function test_the_holder_marker_is_cleared_when_the_chunk_ends(): void
    {
        $broadcast = $this->sending(1);

        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        $this->assertNull(Cache::get(SendBroadcastChunk::holderKey($broadcast->id)));
        $this->assertSame('sent', $broadcast->fresh()->status);
    }

    public function test_a_failed_job_of_a_superseded_chain_does_not_fail_the_broadcast(): void
    {
        $broadcast = $this->sending(1);
        Cache::forever(SendBroadcastChunk::chainKey($broadcast->id), 'new-chain');

        (new SendBroadcastChunk($broadcast->id, 'old-chain'))->failed(new \RuntimeException('killed'));

        $this->assertSame('sending', $broadcast->fresh()->status);
    }

    public function test_the_job_survives_restarts_and_counts_only_real_exceptions(): void
    {
        $job = new SendBroadcastChunk(1);

        $this->assertSame(3, $job->maxExceptions);
        $this->assertTrue($job->retryUntil() > now()->addHours(23));
        $this->assertFalse(property_exists($job, 'tries'));
    }

    public function test_reap_restarts_a_stalled_broadcast_instead_of_failing_it(): void
    {
        Queue::fake();
        $broadcast = $this->sending(2);
        $broadcast->recipients()->where('email', 'r1@dest.com')->update(['status' => 'sent']);
        $this->backdate($broadcast, 45);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        $this->assertSame('sending', $broadcast->fresh()->status);
        $this->assertSame('pending', $broadcast->recipients()->where('email', 'r2@dest.com')->value('status'));
        $chain = Cache::get(SendBroadcastChunk::chainKey($broadcast->id));
        $this->assertNotNull($chain);
        Queue::assertPushed(SendBroadcastChunk::class, fn ($job) => $job->chain === $chain);

        // The next sweep in the same window does not stack another restart.
        $this->artisan('broadcasts:reap')->assertSuccessful();
        Queue::assertPushed(SendBroadcastChunk::class, 1);
    }

    public function test_reap_restarts_a_broadcast_whose_snapshot_never_finished(): void
    {
        Queue::fake();
        $broadcast = $this->sending(0);
        $this->backdate($broadcast, 45);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        Queue::assertPushed(PrepareBroadcast::class, fn ($job) => $job->broadcastId === $broadcast->id);
        Queue::assertNotPushed(SendBroadcastChunk::class);
    }

    public function test_a_restarted_broadcast_finishes_the_rest_end_to_end(): void
    {
        $broadcast = $this->sending(3);
        $broadcast->recipients()->where('email', 'r1@dest.com')->update(['status' => 'sent']);
        // An old job of the dead chain is still around; the restart wins.
        Cache::forever(SendBroadcastChunk::chainKey($broadcast->id), 'dead-chain');
        $this->backdate($broadcast, 45);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['r2@dest.com', 'r3@dest.com'], $this->fakeSes->sent);
        $this->assertSame('sent', $broadcast->fresh()->status);

        (new SendBroadcastChunk($broadcast->id, 'dead-chain'))->handle(app(SendCore::class));
        $this->assertCount(2, $this->fakeSes->sent);
    }

    public function test_reap_gives_up_after_the_give_up_window(): void
    {
        Queue::fake();
        $broadcast = $this->sending(2);
        $broadcast->recipients()->where('email', 'r1@dest.com')->update(['status' => 'sending']);
        $this->backdate($broadcast, 25 * 60);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame('failed', $broadcast->status);
        $this->assertStringContainsString('24 hours', $broadcast->error);
        $this->assertSame('interrupted', $broadcast->recipients()->where('email', 'r1@dest.com')->value('error'));
        $this->assertSame('stalled', $broadcast->recipients()->where('email', 'r2@dest.com')->value('error'));
        Queue::assertNothingPushed();
    }
}
