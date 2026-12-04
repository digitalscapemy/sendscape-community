<?php

namespace Tests\Feature;

use App\Models\SendLogEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SendLogTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_drawer_endpoint_returns_the_timeline_oldest_first_and_only_to_the_owner(): void
    {
        $user = User::factory()->create();
        $log = $user->sendLogs()->create(['from_address' => 'hi@example.com', 'to_address' => 'a@dest.com', 'status' => 'delivered']);
        SendLogEvent::record($log, 'opened', 'later', null, ['ip' => '203.0.113.9', 'bot' => false], '2026-09-10T16:00:00.000Z');
        SendLogEvent::record($log, 'delivered', 'x', 'a@dest.com', ['smtp_response' => '250 ok'], '2026-09-10T15:00:00.000Z');

        Sanctum::actingAs($user);
        $data = $this->getJson("/api/send-logs/{$log->id}")->assertOk()->json('data');

        $this->assertSame(['delivered', 'opened'], array_column($data['events'], 'type'));
        $this->assertSame('a@dest.com', $data['events'][0]['recipient']);
        $this->assertSame(['smtp_response' => '250 ok'], $data['events'][0]['detail']);
        $this->assertFalse($data['events'][1]['detail']['bot']);
        $this->assertArrayHasKey('open_count', $data);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/send-logs/{$log->id}")->assertNotFound();
    }
}
