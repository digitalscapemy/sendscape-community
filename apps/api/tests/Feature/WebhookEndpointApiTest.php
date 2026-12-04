<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\DnsLookup;
use App\Support\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WebhookEndpointApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return match ($host) {
                    'internal.example.com' => ['10.0.0.5'],
                    'nowhere.example.com' => [],
                    default => ['93.184.216.34'],
                };
            }
        });
        $this->user = User::factory()->create();
        $this->user->forceFill(['webhook_limit' => 2])->save();
        Sanctum::actingAs($this->user);
    }

    protected function create(array $over = [])
    {
        return $this->postJson('/api/webhooks', $over + ['url' => 'https://hooks.example.com/sendscape', 'events' => ['email.sent', 'email.bounced']]);
    }

    public function test_create_returns_the_secret_once_and_never_again(): void
    {
        $response = $this->create(['description' => 'Prod'])->assertCreated();

        $this->assertStringStartsWith('whsec_', $response->json('secret'));
        $this->assertSame(['email.sent', 'email.bounced'], $response->json('data.events'));
        $this->assertTrue($response->json('data.enabled'));
        $this->assertArrayNotHasKey('secret', $response->json('data'));

        $list = $this->getJson('/api/webhooks')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertArrayNotHasKey('secret', $list[0]);
        $this->assertTrue(SecurityEvent::where('user_id', $this->user->id)->where('event', 'webhook.created')->exists());
    }

    public function test_url_and_event_validation(): void
    {
        $this->create(['url' => 'http://hooks.example.com/x'])->assertStatus(422)->assertJsonValidationErrors(['url']);
        $this->create(['url' => 'https://internal.example.com/x'])->assertStatus(422)->assertJsonValidationErrors(['url']);
        $this->create(['url' => 'https://nowhere.example.com/x'])->assertStatus(422)->assertJsonValidationErrors(['url']);
        $this->create(['url' => 'https://localhost/x'])->assertStatus(422)->assertJsonValidationErrors(['url']);
        $this->create(['events' => ['email.unknown']])->assertStatus(422)->assertJsonValidationErrors(['events.0']);
        $this->create(['events' => []])->assertStatus(422)->assertJsonValidationErrors(['events']);
        $this->assertSame(0, WebhookEndpoint::count());
    }

    public function test_the_plan_limit_is_enforced(): void
    {
        $this->create()->assertCreated();
        $this->create(['url' => 'https://hooks.example.com/two'])->assertCreated();
        $this->create(['url' => 'https://hooks.example.com/three'])->assertStatus(422);
        $this->assertSame(2, WebhookEndpoint::count());
    }

    public function test_update_re_enable_delete_and_ownership(): void
    {
        $id = $this->create()->json('data.id');
        WebhookEndpoint::whereKey($id)->update(['enabled' => false, 'failure_streak' => 50, 'disabled_at' => now()]);

        $this->patchJson("/api/webhooks/{$id}", ['enabled' => true, 'events' => ['email.delivered'], 'description' => 'x'])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.failure_streak', 0)
            ->assertJsonPath('data.disabled_at', null)
            ->assertJsonPath('data.events', ['email.delivered']);

        $this->patchJson("/api/webhooks/{$id}", ['url' => 'https://internal.example.com/x'])->assertStatus(422)->assertJsonValidationErrors(['url']);

        $stranger = User::factory()->create();
        $stranger->forceFill(['webhook_limit' => 2])->save();
        [$theirs] = WebhookEndpoint::mint($stranger, 'https://hooks.example.com/theirs', ['email.sent']);
        $this->patchJson("/api/webhooks/{$theirs->id}", ['description' => 'mine now'])->assertNotFound();
        $this->deleteJson("/api/webhooks/{$theirs->id}")->assertNotFound();
        $this->getJson("/api/webhooks/{$theirs->id}/deliveries")->assertNotFound();

        WebhookDelivery::insertOrIgnore(['endpoint_id' => $id, 'event' => 'email.sent', 'event_id' => 'e1', 'payload' => '{}', 'status' => 'failed', 'created_at' => now()]);
        $this->deleteJson("/api/webhooks/{$id}")->assertOk();
        $this->assertSame(0, WebhookDelivery::where('endpoint_id', $id)->count());
        $this->assertSame(1, WebhookEndpoint::count());
    }

    public function test_send_test_posts_a_signed_test_event_and_reports_the_answer(): void
    {
        $created = $this->create()->assertCreated();
        $id = $created->json('data.id');
        $secret = $created->json('secret');

        Http::fake(['hooks.example.com/*' => Http::sequence()->push('ok', 200)->push('nope', 500)]);
        $this->postJson("/api/webhooks/{$id}/test")->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.status_code', 200);
        Http::assertSent(fn (ClientRequest $r) => $r->hasHeader('Sendscape-Event', 'webhook.test')
            && WebhookSignature::verify($secret, $r->body(), $r->header('Sendscape-Timestamp')[0], $r->header('Sendscape-Signature')[0]));

        $this->postJson("/api/webhooks/{$id}/test")->assertOk()
            ->assertJsonPath('data.ok', false)
            ->assertJsonPath('data.error', 'HTTP 500');

        $this->assertSame(0, WebhookDelivery::count(), 'a test is not a delivery');
    }

    public function test_rotate_secret_invalidates_the_old_one(): void
    {
        $created = $this->create()->assertCreated();
        $id = $created->json('data.id');
        $old = $created->json('secret');

        $new = $this->postJson("/api/webhooks/{$id}/rotate-secret")->assertOk()->json('secret');

        $this->assertNotSame($old, $new);
        $this->assertStringStartsWith('whsec_', $new);
        $this->assertSame($new, WebhookEndpoint::find($id)->secret);
        $this->assertTrue(SecurityEvent::where('event', 'webhook.secret_rotated')->exists());
    }

    public function test_deliveries_list_and_retry(): void
    {
        $id = $this->create()->json('data.id');
        WebhookDelivery::insertOrIgnore(['endpoint_id' => $id, 'event' => 'email.sent', 'event_id' => 'e1', 'payload' => json_encode(['type' => 'email.sent']), 'status' => 'failed', 'attempts' => 8, 'last_error' => 'HTTP 500', 'created_at' => now()]);
        WebhookDelivery::insertOrIgnore(['endpoint_id' => $id, 'event' => 'email.bounced', 'event_id' => 'e2', 'payload' => '{}', 'status' => 'delivered', 'attempts' => 1, 'created_at' => now()]);
        $failed = WebhookDelivery::where('event_id', 'e1')->first();

        $page = $this->getJson("/api/webhooks/{$id}/deliveries")->assertOk()->json();
        $this->assertSame(2, $page['total']);
        $this->assertSame(['e2', 'e1'], array_column($page['data'], 'event_id'));
        $this->assertSame(1, $this->getJson("/api/webhooks/{$id}/deliveries?status=failed")->json('total'));

        Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
        $this->postJson("/api/webhooks/{$id}/deliveries/{$failed->id}/retry")->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.attempts', 1);

        $delivered = WebhookDelivery::where('event_id', 'e2')->first();
        $this->postJson("/api/webhooks/{$id}/deliveries/{$delivered->id}/retry")->assertStatus(422);
    }
}
