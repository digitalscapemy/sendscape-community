<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\User;
use App\Services\DeliveryHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function logs(User $user, string $from, string $status, int $n, int $hoursAgo, string $channel = 'smtp'): void
    {
        for ($i = 0; $i < $n; $i++) {
            $log = SendLog::create(['user_id' => $user->id, 'from_address' => $from, 'to_address' => "r{$i}@dest.com", 'status' => $status, 'channel' => $channel]);
            $log->forceFill(['created_at' => now()->subHours($hoursAgo)])->save();
        }
    }

    public function test_scan_groups_sent_rows_by_host_across_users_inside_the_window(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->logs($a, 'info@News.Acme-Events.com', 'accepted', 30, 5);
        $this->logs($b, 'other@news.acme-events.com', 'accepted', 10, 5);   // same host, other user
        $this->logs($a, 'no-reply@beta-shop.com', 'delivered', 18, 5);
        $this->logs($a, 'no-reply@beta-shop.com', 'bounced', 1, 5);
        $this->logs($a, 'no-reply@beta-shop.com', 'delayed', 1, 5);
        $this->logs($a, 'no-reply@beta-shop.com', 'rejected', 7, 5);        // never sent: not counted
        $this->logs($a, 'x@sandbox.sendscape.ai', 'accepted', 9, 5, 'sandbox');
        $this->logs($a, 'info@news.acme-events.com', 'accepted', 50, 40);   // outside the window
        $this->logs($a, 'info@news.acme-events.com', 'accepted', 50, 1);    // too fresh (inside the lag)

        $rows = app(DeliveryHealth::class)->scan(now()->subHours(26), now()->subHours(2));

        $this->assertSame(['news.acme-events.com', 'beta-shop.com'], array_column($rows, 'host'), 'worst first');
        $this->assertSame(['host' => 'news.acme-events.com', 'total' => 40, 'stuck' => 40, 'delayed' => 0, 'delivered' => 0, 'bounced' => 0, 'complained' => 0, 'stuck_share' => 1.0], $rows[0]);
        $this->assertSame(20, $rows[1]['total']);
        $this->assertSame(0, $rows[1]['stuck']);
        $this->assertSame(1, $rows[1]['delayed']);
        $this->assertSame(0.0, $rows[1]['stuck_share']);
    }

    public function test_alert_thresholds(): void
    {
        $health = app(DeliveryHealth::class);
        $row = fn (string $host, int $total, int $stuck) => ['host' => $host, 'total' => $total, 'stuck' => $stuck, 'delayed' => 0, 'delivered' => $total - $stuck, 'bounced' => 0, 'complained' => 0, 'stuck_share' => $total ? round($stuck / $total, 4) : 0.0];

        $alerts = $health->alerts([
            $row('tiny.my', 10, 10),        // under the minimum volume
            $row('fine.my', 200, 10),       // 5%, under both
            $row('share.my', 40, 10),       // 25% share
            $row('pile.my', 1000, 60),      // 6% but 60 stuck
        ]);

        $this->assertSame(['share.my', 'pile.my'], array_column($alerts, 'host'));
    }

    public function test_the_command_warns_once_a_day_per_host_and_never_on_a_dry_run(): void
    {
        Cache::flush();
        Log::spy();
        $user = User::factory()->create();
        $this->logs($user, 'info@news.acme-events.com', 'accepted', 30, 5);
        $this->logs($user, 'no-reply@beta-shop.com', 'delivered', 30, 5);

        $this->artisan('platform:delivery-health', ['--dry-run' => true])
            ->expectsOutputToContain('news.acme-events.com: 30 of 30 sends still accepted after 2h (100%)')
            ->expectsOutputToContain('1 host(s) over threshold')
            ->assertSuccessful();
        Log::shouldNotHaveReceived('warning');

        $this->artisan('platform:delivery-health')->assertSuccessful();
        $this->artisan('platform:delivery-health')->assertSuccessful();
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_superadmin_endpoint_serves_the_scan_to_operators_only(): void
    {
        Cache::flush();
        $user = User::factory()->create();
        $this->logs($user, 'info@news.acme-events.com', 'accepted', 25, 3);

        Sanctum::actingAs($user);
        $this->getJson('/api/superadmin/delivery-health')->assertForbidden();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $data = $this->getJson('/api/superadmin/delivery-health')->assertOk()->json('data');

        $this->assertSame('news.acme-events.com', $data['rows'][0]['host']);
        $this->assertSame(25, $data['rows'][0]['stuck']);
        $this->assertSame(['news.acme-events.com'], $data['alerting']);
        $this->assertArrayHasKey('from', $data['window']);
    }
}
