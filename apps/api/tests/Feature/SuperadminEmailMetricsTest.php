<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminEmailMetricsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->superadmin()->create();
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function domain(User $user, string $name): Domain
    {
        return Domain::create([
            'user_id' => $user->id,
            'domain' => $name,
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
    }

    private function log(User $user, string $status, ?Domain $domain = null, array $attrs = []): SendLog
    {
        $log = SendLog::create(array_merge([
            'user_id' => $user->id,
            'domain_id' => $domain?->id,
            'from_address' => 'hi@example.com',
            'to_address' => 'dest@x.com',
            'subject' => 'Hi',
            'channel' => 'api',
            'status' => $status,
        ], $attrs));
        $log->forceFill(['created_at' => now()->setTime(10, 0)])->save();

        return $log;
    }

    public function test_regular_user_gets_403(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/superadmin/email-metrics')->assertStatus(403);
        $this->getJson('/api/superadmin/email-metrics/users')->assertStatus(403);
        $this->getJson('/api/superadmin/email-metrics/domains')->assertStatus(403);
    }

    public function test_counts_every_account_and_skips_sandbox(): void
    {
        $this->admin();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->log($a, 'delivered');
        $this->log($a, 'bounced');
        $this->log($b, 'delivered');
        $this->log($b, 'rejected');
        $this->log($b, 'delivered', null, ['channel' => 'sandbox']);

        $data = $this->getJson('/api/superadmin/email-metrics?range=7')->assertOk()->json('data');

        $this->assertSame(3, $data['totals']['sent']);
        $this->assertSame(2, $data['totals']['delivered']);
        $this->assertSame(1, $data['totals']['failed']);
        $this->assertCount(7, $data['days']);
    }

    public function test_region_filter_and_breakdown(): void
    {
        config([
            'services.ses.region' => 'ap-southeast-1',
            'ses_regions.regions' => [
                'ap-southeast-1' => ['label' => 'Singapore', 'flag' => '', 'sns_topic_arn' => null],
                'us-east-1' => ['label' => 'N. Virginia', 'flag' => '', 'sns_topic_arn' => null],
            ],
            'ses_regions.enabled' => ['ap-southeast-1', 'us-east-1'],
        ]);
        $admin = $this->admin();
        $a = User::factory()->create();
        $sg = $this->domain($a, 'sg.test');
        $us = $this->domain($a, 'us.test');
        $us->forceFill(['region' => 'us-east-1'])->save();

        $this->log($a, 'delivered', $sg);
        $this->log($a, 'delivered');           // no domain row = default region
        $this->log($a, 'delivered', $us);
        $this->log($a, 'bounced', $us);
        $this->log($a, 'rejected', $us);       // never reached SES

        $us_ = $this->getJson('/api/superadmin/email-metrics?range=7&region=us-east-1')->assertOk()->json('data');
        $this->assertSame(2, $us_['totals']['sent']);
        $this->assertSame(1, $us_['totals']['failed']);

        $sg_ = $this->getJson('/api/superadmin/email-metrics?range=7&region=ap-southeast-1')->json('data');
        $this->assertSame(2, $sg_['totals']['sent']);

        $all = $this->getJson('/api/superadmin/email-metrics?range=7')->json('data');
        $this->assertSame(['ap-southeast-1', 'us-east-1'], array_column($all['regions'], 'id'));
        $byRegion = collect($all['by_region'])->keyBy('id');
        $this->assertSame(2, $byRegion['us-east-1']['sent']);
        $this->assertSame(0.5, $byRegion['us-east-1']['bounce_rate']);
        $this->assertSame(2, $byRegion['ap-southeast-1']['sent']);

        $this->getJson('/api/superadmin/email-metrics?region=mars-1')->assertStatus(422);

        // Send Log honours the same scope, so a tile click keeps it.
        $logs = $this->getJson('/api/superadmin/send-logs?region=us-east-1')->assertOk()->json('data');
        $this->assertCount(3, $logs);
    }

    public function test_user_and_domain_filters(): void
    {
        $this->admin();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $d1 = $this->domain($a, 'one.test');
        $d2 = $this->domain($a, 'two.test');
        $this->log($a, 'delivered', $d1);
        $this->log($a, 'delivered', $d2);
        $this->log($a, 'bounced', $d2);
        $this->log($b, 'delivered');

        $byUser = $this->getJson("/api/superadmin/email-metrics?range=7&user_id={$a->id}")->json('data');
        $this->assertSame(3, $byUser['totals']['sent']);

        $byDomain = $this->getJson("/api/superadmin/email-metrics?range=all&domain_id={$d2->id}")->json('data');
        $this->assertSame(2, $byDomain['totals']['sent']);
        $this->assertSame(1, $byDomain['totals']['bounced']);
        $this->assertNull($byDomain['previous']);

        // A domain that is not the user's matches nothing.
        $none = $this->getJson("/api/superadmin/email-metrics?range=7&user_id={$b->id}&domain_id={$d1->id}")->json('data');
        $this->assertSame(0, $none['totals']['sent']);
    }

    public function test_top_users_and_domains_rank_by_real_sends(): void
    {
        $this->admin();
        $a = User::factory()->create(['email' => 'big@x.test']);
        $b = User::factory()->create(['email' => 'small@x.test']);
        $d = $this->domain($a, 'big.test');
        foreach (range(1, 3) as $i) {
            $this->log($a, 'delivered', $d);
        }
        $this->log($a, 'bounced', $d);
        $this->log($b, 'delivered');
        $this->log($b, 'failed');

        $data = $this->getJson('/api/superadmin/email-metrics?range=7')->json('data');

        $this->assertSame('big@x.test', $data['top_users'][0]['email']);
        $this->assertSame(4, $data['top_users'][0]['sent']);
        $this->assertSame(0.25, $data['top_users'][0]['bounce_rate']);
        $this->assertSame(1, $data['top_users'][1]['sent']);
        $this->assertSame('big.test', $data['top_domains'][0]['domain']);
        $this->assertCount(1, $data['top_domains']);
    }

    public function test_pickers_search_and_scope(): void
    {
        $this->admin();
        $a = User::factory()->create(['email' => 'alice@x.test']);
        $b = User::factory()->create(['email' => 'bob@x.test']);
        $this->domain($a, 'alice.test');
        $this->domain($b, 'bob.test');

        $users = $this->getJson('/api/superadmin/email-metrics/users?search=alice')->json('data');
        $this->assertSame(['alice@x.test'], array_column($users, 'email'));

        $all = $this->getJson('/api/superadmin/email-metrics/domains')->json('data');
        $this->assertSame(['alice.test', 'bob.test'], array_column($all, 'domain'));

        $scoped = $this->getJson("/api/superadmin/email-metrics/domains?user_id={$b->id}")->json('data');
        $this->assertSame(['bob.test'], array_column($scoped, 'domain'));
        $this->assertSame('bob@x.test', $scoped[0]['user_email']);
    }
}
