<?php

namespace Tests\Feature;

use App\Jobs\SendBroadcastChunk;
use App\Models\AccountRestriction;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Services\StagedSending;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Staged broadcasts (2026-12-05): waves of 50, 100, 200, 1,000, 5,000, a
 * wait for each wave's results, and a pause on a dirty list.
 */
class StagedBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Broadcast $broadcast;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['marketing.send_delay_ms' => 0, 'queue.default' => 'database']);
        Queue::fake();

        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public int $n = 0;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                return 'fake-'.(++$this->n);
            }
        });

        $this->user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        $this->broadcast = $this->user->broadcasts()->create([
            'from_address' => 'news@example.com', 'subject' => 'Hello', 'html' => '<p>Hi</p>',
            'editor_mode' => 'rich', 'audience_type' => 'all',
        ]);
        $this->broadcast->forceFill(['status' => 'sending', 'domain_id' => $domain->id, 'started_at' => now()])->save();
    }

    protected function recipients(int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $c = $this->user->contacts()->create(['email' => "r{$i}@dest.com"]);
            BroadcastRecipient::create(['broadcast_id' => $this->broadcast->id, 'contact_id' => $c->id, 'email' => $c->email, 'status' => 'pending']);
        }
        $this->broadcast->forceFill(['total_recipients' => $n])->save();
    }

    protected function tick(): void
    {
        (new SendBroadcastChunk($this->broadcast->id))->handle(app(SendCore::class));
        $this->broadcast->refresh();
    }

    protected function sent(): int
    {
        return $this->broadcast->recipients()->where('status', 'sent')->count();
    }

    protected function settle(int $bounces = 0): void
    {
        $ids = SendLog::where('channel', 'broadcast')->where('status', 'accepted')->orderBy('id')->pluck('id');
        SendLog::whereIn('id', $ids->take($bounces))->update(['status' => 'bounced', 'bounce_type' => 'Permanent']);
        SendLog::whereIn('id', $ids->slice($bounces))->update(['status' => 'delivered']);
    }

    public function test_a_clean_list_goes_out_wave_by_wave(): void
    {
        $this->recipients(120);

        $this->tick();
        $this->assertSame(50, $this->sent(), 'wave 1 is 50');

        $this->tick();
        $this->assertSame(50, $this->sent(), 'then it waits for the results');
        $this->assertNotNull($this->broadcast->stage_completed_at);
        $this->assertSame('sending', $this->broadcast->status);
        $this->assertSame(1, $this->broadcast->present()['staging']['wave']);
        $this->assertTrue($this->broadcast->present()['staging']['waiting']);

        // Inside the minimum wait nothing moves, even when all is settled.
        $this->settle();
        $this->travel(60)->seconds();
        $this->tick();
        $this->assertSame(50, $this->sent());

        $this->travel(90)->seconds();
        $this->tick();
        $this->assertSame(120, $this->sent(), 'wave 2 (100) covers the remaining 70');
        $this->assertSame(1, $this->broadcast->stage);

        $this->tick();
        $this->assertSame('sent', $this->broadcast->status);
        Queue::assertPushed(SendBroadcastChunk::class);
    }

    public function test_it_waits_for_results_but_never_longer_than_the_maximum(): void
    {
        $this->recipients(80);
        $this->tick();
        $this->tick(); // wave done, wait starts

        // Nothing settled yet: past the minimum it keeps polling...
        $this->travel(300)->seconds();
        $this->tick();
        $this->assertSame(50, $this->sent());

        // ...until the maximum, then it judges what it has.
        $this->travel(700)->seconds();
        $this->tick();
        $this->assertSame(80, $this->sent());
    }

    public function test_a_dirty_list_pauses_after_the_first_50(): void
    {
        $this->recipients(500);
        $this->tick();
        $this->tick();
        $this->settle(bounces: 10);
        $this->travel(150)->seconds();
        $this->tick();

        $this->assertSame('paused', $this->broadcast->status);
        $this->assertSame(50, $this->sent());
        $this->assertSame(450, $this->broadcast->recipients()->where('status', 'pending')->count(), 'the rest waits for a resume');
        $this->assertStringContainsString('after wave 1', $this->broadcast->error);
        $this->assertTrue(AccountRestriction::where('user_id', $this->user->id)->where('type', AccountRestriction::REVIEW)->exists());

        // Paused means paused: the job does nothing more.
        $this->tick();
        $this->assertSame(50, $this->sent());
    }

    public function test_two_old_addresses_in_50_do_not_stop_a_clean_list(): void
    {
        $this->recipients(100);
        $this->tick();
        $this->tick();
        $this->settle(bounces: 2);
        $this->travel(150)->seconds();
        $this->tick();

        $this->assertSame('sending', $this->broadcast->status);
        $this->assertSame(100, $this->sent());
    }

    public function test_resume_restarts_the_waves_on_what_is_left(): void
    {
        $this->recipients(300);
        $this->tick();
        $this->tick();
        $this->settle(bounces: 10);
        $this->travel(150)->seconds();
        $this->tick();
        $this->assertSame('paused', $this->broadcast->status);

        Sanctum::actingAs($this->user);
        $this->postJson("/api/broadcasts/{$this->broadcast->id}/resume")->assertOk()->assertJsonPath('data.status', 'sending');
        $this->broadcast->refresh();
        $this->assertSame(0, $this->broadcast->stage);
        $this->assertNotNull($this->broadcast->staged_since);

        // The old bounces no longer count: a new first wave of 50 goes out.
        $this->travel(1)->seconds();
        $this->tick();
        $this->assertSame(100, $this->sent());
    }

    public function test_a_broadcast_can_only_be_resumed_a_limited_number_of_times(): void
    {
        $this->recipients(600);
        Sanctum::actingAs($this->user);

        foreach ([1, 2] as $round) {
            $this->tick();
            $this->tick();
            $this->settle(bounces: 10);
            $this->travel(150)->seconds();
            $this->tick();
            $this->assertSame('paused', $this->broadcast->status, "round {$round}");
            $this->postJson("/api/broadcasts/{$this->broadcast->id}/resume")->assertOk();
            $this->broadcast->refresh();
            $this->travel(1)->seconds();
        }

        $this->tick();
        $this->tick();
        $this->settle(bounces: 10);
        $this->travel(150)->seconds();
        $this->tick();
        $this->assertSame('paused', $this->broadcast->status);
        $this->assertFalse($this->broadcast->present()['staging']['can_resume']);
        $this->postJson("/api/broadcasts/{$this->broadcast->id}/resume")->assertStatus(409)->assertJsonPath('error', 'resume_limit_reached');
        $this->assertSame(150, $this->sent(), 'three waves of 50, never more');
    }

    public function test_resume_is_atomic(): void
    {
        $this->broadcast->forceFill(['status' => 'paused'])->save();
        $stages = app(StagedSending::class);

        $this->assertTrue($stages->resume($this->broadcast));
        $this->assertFalse($stages->resume($this->broadcast), 'a second resume starts nothing');
    }

    public function test_stop_closes_a_paused_broadcast(): void
    {
        $this->recipients(200);
        $this->tick();
        $this->tick();
        $this->settle(bounces: 10);
        $this->travel(150)->seconds();
        $this->tick();

        Sanctum::actingAs($this->user);
        $this->postJson("/api/broadcasts/{$this->broadcast->id}/stop")->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertSame(150, $this->broadcast->recipients()->where('status', 'skipped')->count());
        $this->postJson("/api/broadcasts/{$this->broadcast->id}/resume")->assertStatus(409);
    }

    public function test_fast_lane_domains_are_not_staged(): void
    {
        $this->broadcast->domain->forceFill(['fast_lane_at' => now()])->save();
        $this->broadcast->unsetRelation('domain');
        $this->recipients(150);

        $this->tick();
        $this->assertSame(150, $this->sent());
        $this->assertNull($this->broadcast->present()['staging']);
    }
}
