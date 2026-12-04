<?php

namespace Tests\Feature;

use App\Jobs\PrepareBroadcast;
use App\Mail\BroadcastFinished;
use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BroadcastScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // 12:00 MYT on a fixed day so every relative window is deterministic.
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00', config('app.timezone')));
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}
        });
    }

    protected function verifiedUser(array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['timezone' => 'America/New_York'], $attrs));
        Domain::create(['user_id' => $user->id, 'domain' => 'example.com', 'verification_status' => 'verified', 'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now()]);
        $user->contacts()->create(['email' => 'a@dest.com', 'first_name' => 'Ana']);
        Sanctum::actingAs($user);

        return $user;
    }

    protected function draft(User $user, array $over = []): Broadcast
    {
        return $user->broadcasts()->create(array_merge([
            'from_address' => 'news@example.com', 'subject' => 'Hi {{first_name|there}}', 'html' => '<p>Hello</p>',
            'editor_mode' => 'rich', 'audience_type' => 'all',
        ], $over));
    }

    protected function schedule(Broadcast $broadcast, string $wallClock, string $tz = 'America/New_York')
    {
        return $this->postJson("/api/broadcasts/{$broadcast->id}/send", ['scheduled_at' => $wallClock, 'timezone' => $tz]);
    }

    public function test_the_wall_clock_is_converted_once_from_the_given_zone_and_stored_as_an_app_instant(): void
    {
        $user = $this->verifiedUser();
        $broadcast = $this->draft($user);

        // 09:30 in New York (EDT, UTC-4) on the 12th = 13:30Z = 21:30 MYT.
        $this->schedule($broadcast, '2026-09-12T09:30')
            ->assertOk()
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.scheduled_at', '2026-09-12T13:30:00.000000Z');

        $this->assertSame('2026-09-12 21:30:00', DB::table('broadcasts')->where('id', $broadcast->id)->value('scheduled_at'));
        $this->assertNotNull($broadcast->fresh()->domain_id);

        // Display preference is display-only: changing it moves nothing.
        $user->forceFill(['timezone' => 'Asia/Tokyo'])->save();
        $this->assertSame('2026-09-12 21:30:00', DB::table('broadcasts')->where('id', $broadcast->id)->value('scheduled_at'));
        $this->getJson("/api/broadcasts/{$broadcast->id}")->assertOk()
            ->assertJsonPath('data.scheduled_at', '2026-09-12T13:30:00.000000Z')
            ->assertJsonPath('data.audience_count', 1);
    }

    public function test_the_window_and_the_zone_are_validated(): void
    {
        $user = $this->verifiedUser();
        $broadcast = $this->draft($user);

        // 12:04 MYT = 00:04 NY: four minutes out.
        $this->schedule($broadcast, '2026-09-11T00:04')->assertStatus(422)->assertJsonPath('message', 'Schedule at least 5 minutes from now.');
        $this->schedule($broadcast, '2026-09-11T00:05')->assertOk();
        // The in-memory instance still reads draft, so save() would see nothing dirty.
        Broadcast::whereKey($broadcast->id)->update(['status' => 'draft', 'scheduled_at' => null]);

        $this->schedule($broadcast, '2026-10-12T00:01')->assertStatus(422)->assertJsonPath('message', 'Schedule within the next 30 days.');
        $this->schedule($broadcast, '2026-09-20T10:00', 'Mars/Olympus')->assertStatus(422);
        $this->postJson("/api/broadcasts/{$broadcast->id}/send", ['scheduled_at' => '2026-09-20T10:00'])->assertStatus(422);
        $this->postJson("/api/broadcasts/{$broadcast->id}/send", ['scheduled_at' => '2026-09-20 10:00', 'timezone' => 'Asia/Kuala_Lumpur'])->assertStatus(422);
        $this->postJson("/api/broadcasts/{$broadcast->id}/send", ['scheduled_at' => '2026-02-30T10:00', 'timezone' => 'Asia/Kuala_Lumpur'])->assertStatus(422);
        $this->assertSame('draft', $broadcast->fresh()->status);
    }

    public function test_the_send_rails_run_at_the_click_when_scheduling(): void
    {
        $user = $this->verifiedUser();
        $broadcast = $this->draft($user, ['from_address' => 'news@unverified.com']);
        $this->schedule($broadcast, '2026-09-20T10:00')->assertStatus(422);

        $broadcast->update(['from_address' => 'news@example.com']);
        $user->contacts()->update(['unsubscribed_at' => now()]);
        $this->schedule($broadcast, '2026-09-20T10:00')->assertStatus(422)->assertJsonPath('message', 'This broadcast has no subscribed recipients.');

        $user->contacts()->update(['unsubscribed_at' => null]);
        $user->forceFill(['is_paused' => true, 'paused_reason' => 'x'])->save();
        $this->schedule($broadcast, '2026-09-20T10:00')->assertStatus(403);
        $this->assertSame('draft', $broadcast->fresh()->status);
    }

    public function test_a_scheduled_broadcast_is_frozen_until_cancelled(): void
    {
        $user = $this->verifiedUser();
        $broadcast = $this->draft($user);
        $this->schedule($broadcast, '2026-09-20T10:00')->assertOk();

        $this->patchJson("/api/broadcasts/{$broadcast->id}", ['subject' => 'X'])->assertStatus(409);
        $this->deleteJson("/api/broadcasts/{$broadcast->id}")->assertStatus(409);
        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertStatus(409);
        $this->schedule($broadcast, '2026-09-21T10:00')->assertStatus(409);

        $this->postJson("/api/broadcasts/{$broadcast->id}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.scheduled_at', null);
        $this->assertNull($broadcast->fresh()->domain_id);
        $this->postJson("/api/broadcasts/{$broadcast->id}/cancel")->assertStatus(409);
        $this->patchJson("/api/broadcasts/{$broadcast->id}", ['subject' => 'X'])->assertOk();
    }

    public function test_the_dispatcher_starts_due_broadcasts_once_and_leaves_future_ones(): void
    {
        Queue::fake();
        $user = $this->verifiedUser();
        $due = $this->draft($user);
        $later = $this->draft($user);
        $this->schedule($due, '2026-09-11T00:10')->assertOk();   // 12:10 MYT
        $this->schedule($later, '2026-09-12T00:10')->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-09-11 12:09:00', config('app.timezone')));
        $this->artisan('broadcasts:dispatch-scheduled')->assertSuccessful();
        $this->assertSame('scheduled', $due->fresh()->status, 'not due yet');
        Queue::assertNothingPushed();

        Carbon::setTestNow(Carbon::parse('2026-09-11 12:10:00', config('app.timezone')));
        $this->artisan('broadcasts:dispatch-scheduled')->assertSuccessful();
        $this->assertSame('sending', $due->fresh()->status);
        // The clock for the superadmin duration starts when it fires, not when it was scheduled.
        $this->assertTrue($due->fresh()->started_at->equalTo(now()));
        $this->assertSame('scheduled', $later->fresh()->status);
        Queue::assertPushed(PrepareBroadcast::class, fn ($job) => $job->broadcastId === $due->id);
        Queue::assertPushed(PrepareBroadcast::class, 1);

        // A second tick in the same minute is a no-op (status re-check).
        $this->artisan('broadcasts:dispatch-scheduled')->assertSuccessful();
        Queue::assertPushed(PrepareBroadcast::class, 1);
    }

    public function test_a_segment_broken_after_scheduling_is_a_readable_failure_never_an_exception(): void
    {
        Queue::fake();
        Mail::fake();
        $user = $this->verifiedUser();
        $segment = $user->contactSegments()->create(['name' => 'Ana', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'first_name', 'op' => 'eq', 'value' => 'Ana']]]]);
        $broadcast = $this->draft($user, ['audience_type' => 'segment', 'segment_id' => $segment->id]);
        $this->schedule($broadcast, '2026-09-11T00:10')->assertOk();

        DB::table('contact_segments')->where('id', $segment->id)->update(['rules' => json_encode(['match' => 'all', 'conditions' => [['field' => 'nope', 'op' => 'eq', 'value' => 'x']]])]);
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:11:00', config('app.timezone')));
        $this->artisan('broadcasts:dispatch-scheduled')->assertSuccessful();

        $this->assertSame('failed', $broadcast->fresh()->status);
        $this->assertSame("This broadcast's segment rules are invalid. Edit the segment and try again.", $broadcast->fresh()->error);
        Queue::assertNothingPushed();
        Mail::assertQueued(BroadcastFinished::class);
    }

    public function test_a_refusal_at_fire_time_fails_the_broadcast_with_a_readable_reason_and_mails_once(): void
    {
        Queue::fake();
        Mail::fake();
        $user = $this->verifiedUser();
        $broadcast = $this->draft($user);
        $this->schedule($broadcast, '2026-09-11T00:10')->assertOk();

        // The domain was disabled after scheduling.
        Domain::where('domain', 'example.com')->update(['sending_enabled' => false]);
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:11:00', config('app.timezone')));
        $this->artisan('broadcasts:dispatch-scheduled')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame('failed', $broadcast->status);
        $this->assertNotEmpty($broadcast->error);
        $this->assertStringNotContainsString('Exception', $broadcast->error);
        $this->assertNotNull($broadcast->sent_at);
        Queue::assertNothingPushed();
        Mail::assertQueued(BroadcastFinished::class, fn ($m) => $m->broadcast->id === $broadcast->id && $m->couldNotStart());
        Mail::assertQueuedCount(1);

        // Paused after scheduling: same shape.
        $other = $this->draft($user);
        Domain::where('domain', 'example.com')->update(['sending_enabled' => true]);
        $this->schedule($other, '2026-09-11T00:20')->assertOk();
        $user->forceFill(['is_paused' => true, 'paused_reason' => 'x'])->save();
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:21:00', config('app.timezone')));
        $this->artisan('broadcasts:dispatch-scheduled')->assertSuccessful();
        $this->assertSame('failed', $other->fresh()->status);
        $this->assertSame('Your account is paused. Contact support.', $other->fresh()->error);
    }
}
