<?php

namespace Tests\Feature;

use App\Console\Commands\PruneLogs;
use App\Contracts\QuotaPolicy;
use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\IdempotencyKey;
use App\Models\SendLog;
use App\Models\SendLogEvent;
use App\Models\User;
use App\Support\InstanceQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LogsPruneTest extends TestCase
{
    use RefreshDatabase;

    protected function log(User $user, int $daysAgo): SendLog
    {
        $log = SendLog::create([
            'user_id' => $user->id,
            'from_address' => 'hi@example.com',
            'to_address' => 'a@dest.com',
            'status' => 'accepted',
        ]);
        $log->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $log;
    }

    public function test_send_logs_follow_the_instance_window_with_a_grace(): void
    {
        // The self-hosted policy: one window for every account.
        config(['quota.log_retention_days' => 30]);
        $this->app->instance(QuotaPolicy::class, new InstanceQuota);

        $user = User::factory()->create();
        $kept = $this->log($user, 20);
        $grace = $this->log($user, 31);   // inside 30 + 2
        $gone = $this->log($user, 40);

        $this->artisan('logs:prune')->assertSuccessful();

        $this->assertNotNull($kept->fresh());
        $this->assertNotNull($grace->fresh());
        $this->assertNull($gone->fresh());
        $this->assertSame(2, PruneLogs::GRACE_DAYS);
    }

    public function test_timeline_events_follow_the_parent_logs_window(): void
    {
        $free = User::factory()->create();
        $old = $this->log($free, 40);
        $recent = $this->log($free, 20);
        SendLogEvent::record($old, 'delivered', 'x');
        SendLogEvent::record($recent, 'delivered', 'x');
        SendLogEvent::where('send_log_id', $old->id)->update(['created_at' => now()->subDays(40)]);
        SendLogEvent::where('send_log_id', $recent->id)->update(['created_at' => now()->subDays(20)]);

        $this->artisan('logs:prune')->expectsOutputToContain('1 timeline events')->assertSuccessful();

        $this->assertSame(0, SendLogEvent::where('send_log_id', $old->id)->count());
        $this->assertSame(1, SendLogEvent::where('send_log_id', $recent->id)->count());
    }

    public function test_expired_idempotency_keys_go_and_live_ones_stay(): void
    {
        $user = User::factory()->create();
        [$key] = ApiKey::mint($user, 'k');
        foreach (['live' => now()->addHours(2), 'dead' => now()->subMinutes(5)] as $name => $expires) {
            IdempotencyKey::insertOrIgnore([
                'api_key_id' => $key->id, 'key_hash' => hash('sha256', $name), 'request_hash' => 'x',
                'status' => 'completed', 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->artisan('logs:prune')->assertSuccessful();

        $this->assertSame(1, IdempotencyKey::count());
        $this->assertSame(hash('sha256', 'live'), IdempotencyKey::first()->key_hash);
    }

    public function test_a_broadcast_recipient_survives_its_pruned_log(): void
    {
        $user = User::factory()->create();
        $log = $this->log($user, 60);
        $broadcast = Broadcast::create(['user_id' => $user->id, 'status' => 'sent', 'from_address' => 'n@example.com', 'subject' => 'x']);
        $recipient = BroadcastRecipient::create(['broadcast_id' => $broadcast->id, 'email' => 'a@dest.com', 'status' => 'sent', 'send_log_id' => $log->id]);

        $this->artisan('logs:prune')->assertSuccessful();

        $this->assertNull($log->fresh());
        $this->assertNotNull($recipient->fresh());
        $this->assertNull($recipient->fresh()->send_log_id);
    }
}
