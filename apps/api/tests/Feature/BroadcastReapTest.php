<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BroadcastReapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function sendingBroadcast(User $user, int $minutesAgo): Broadcast
    {
        $broadcast = Broadcast::create([
            'user_id' => $user->id, 'status' => 'sending', 'from_address' => 'news@example.com', 'subject' => 'Hi',
        ]);
        // Backdate without touching updated_at through Eloquent.
        Broadcast::whereKey($broadcast->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);

        return $broadcast->fresh();
    }

    // Stalled for less than the give-up window = restarted instead
    // (BroadcastRestartTest); past it the broadcast is failed.
    public function test_a_broadcast_stalled_past_the_give_up_window_is_failed_and_its_pending_recipients_skipped(): void
    {
        $user = User::factory()->create();
        $broadcast = $this->sendingBroadcast($user, 25 * 60);
        BroadcastRecipient::create(['broadcast_id' => $broadcast->id, 'email' => 'a@example.com', 'status' => 'sent']);
        BroadcastRecipient::create(['broadcast_id' => $broadcast->id, 'email' => 'b@example.com', 'status' => 'pending']);
        BroadcastRecipient::whereIn('email', ['a@example.com', 'b@example.com'])->update(['updated_at' => now()->subMinutes(25 * 60)]);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame('failed', $broadcast->status);
        $this->assertStringContainsString('stalled', $broadcast->error);
        $this->assertSame(1, $broadcast->sent_count);
        $this->assertSame(1, $broadcast->skipped_count);
        $this->assertSame('skipped', BroadcastRecipient::where('email', 'b@example.com')->value('status'));
    }

    public function test_a_broadcast_that_is_still_making_progress_is_left_alone(): void
    {
        $user = User::factory()->create();
        $broadcast = $this->sendingBroadcast($user, 45);
        // A recipient touched a minute ago = the worker is alive.
        BroadcastRecipient::create(['broadcast_id' => $broadcast->id, 'email' => 'a@example.com', 'status' => 'sent']);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        $this->assertSame('sending', $broadcast->fresh()->status);
    }

    public function test_a_scheduled_broadcast_is_never_reaped(): void
    {
        $user = User::factory()->create();
        $broadcast = Broadcast::create([
            'user_id' => $user->id, 'status' => 'scheduled', 'from_address' => 'news@example.com', 'subject' => 'Hi',
            'scheduled_at' => now()->addDays(3),
        ]);
        Broadcast::whereKey($broadcast->id)->update(['updated_at' => now()->subHours(5)]);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        $this->assertSame('scheduled', $broadcast->fresh()->status);
    }

    public function test_a_just_dispatched_broadcast_is_left_alone(): void
    {
        $user = User::factory()->create();
        $broadcast = $this->sendingBroadcast($user, 2);

        $this->artisan('broadcasts:reap')->assertSuccessful();

        $this->assertSame('sending', $broadcast->fresh()->status);
    }
}
