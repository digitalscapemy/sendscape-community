<?php

namespace Tests\Feature;

use App\Models\Suppression;
use App\Models\User;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuppressionEventsTest extends TestCase
{
    use RefreshDatabase;

    protected WebhookDispatcher $spy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = ['event' => $event, 'user_id' => $user->id, 'data' => $data, 'dedupe' => $dedupe];
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);
    }

    public function test_manual_add_emits_created_once_and_delete_emits_deleted(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/suppressions', ['address' => 'Ali@Dest.com'])->assertCreated();
        $this->postJson('/api/suppressions', ['address' => 'ali@dest.com'])->assertCreated();

        $this->assertSame(['suppression.created'], array_column($this->spy->events, 'event'));
        $this->assertSame('ali@dest.com', $this->spy->events[0]['data']['address']);
        $this->assertSame('manual', $this->spy->events[0]['data']['reason']);
        $this->assertSame($user->id, $this->spy->events[0]['user_id']);

        $id = Suppression::where('address', 'ali@dest.com')->value('id');
        $this->deleteJson("/api/suppressions/{$id}")->assertOk();

        $this->assertSame('suppression.deleted', $this->spy->events[1]['event']);
        $this->assertSame('ali@dest.com', $this->spy->events[1]['data']['address']);
        $this->assertSame("suppression.deleted:{$id}", $this->spy->events[1]['dedupe']);
        $this->assertDatabaseMissing('suppressions', ['id' => $id]);
    }
}
