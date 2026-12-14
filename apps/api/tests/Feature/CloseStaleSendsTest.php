<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CloseStaleSendsTest extends TestCase
{
    use RefreshDatabase;

    private function log(string $status, int $hoursAgo, ?string $reason = null): SendLog
    {
        $log = User::factory()->create()->sendLogs()->create([
            'from_address' => 'hi@example.com',
            'to_address' => 'user@gmail.com',
            'status' => $status,
            'status_reason' => $reason,
        ]);
        $log->forceFill(['created_at' => now()->subHours($hoursAgo)])->save();

        return $log;
    }

    public function test_only_in_transit_sends_older_than_48_hours_are_marked_and_the_status_is_kept(): void
    {
        $oldAccepted = $this->log('accepted', 50);
        $oldDelayed = $this->log('delayed', 72, 'Recipient inbox full (4.2.2)');
        $fresh = $this->log('accepted', 2);
        $delivered = $this->log('delivered', 100);

        $this->artisan('sends:close-stale')->assertSuccessful();

        $this->assertSame(SendLog::STALE_REASON, $oldAccepted->fresh()->status_reason);
        $this->assertSame('accepted', $oldAccepted->fresh()->status);
        $this->assertSame(SendLog::STALE_REASON.' (last: Recipient inbox full (4.2.2))', $oldDelayed->fresh()->status_reason);
        $this->assertSame('delayed', $oldDelayed->fresh()->status);
        $this->assertNull($fresh->fresh()->status_reason);
        $this->assertNull($delivered->fresh()->status_reason);

        // A second run leaves marked rows alone.
        $this->artisan('sends:close-stale')->assertSuccessful();
        $this->assertSame(SendLog::STALE_REASON.' (last: Recipient inbox full (4.2.2))', $oldDelayed->fresh()->status_reason);
    }

    public function test_delay_reason_maps_known_and_unknown_types(): void
    {
        $this->assertSame('Recipient inbox full (4.2.2)', SendLog::delayReason('MailboxFull', '4.2.2'));
        $this->assertSame('Delayed by the recipient server, retrying', SendLog::delayReason('SomethingNew'));
        $this->assertSame('Delayed by the recipient server, retrying', SendLog::delayReason(null, ''));
    }
}
