<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhook;
use App\Mail\WebhookEndpointDisabled;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\DnsLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebhookDeliveryJobTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected WebhookEndpoint $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return $host === 'private.example.com' ? ['10.0.0.5'] : ['93.184.216.34'];
            }
        });
        $this->user = User::factory()->create();
        [$this->endpoint] = WebhookEndpoint::mint($this->user, 'https://example.com/hooks', ['email.sent']);
    }

    protected function delivery(array $over = []): WebhookDelivery
    {
        WebhookDelivery::insertOrIgnore(array_merge([
            'endpoint_id' => $this->endpoint->id,
            'event' => 'email.sent',
            'event_id' => 'evt_'.uniqid(),
            'payload' => json_encode(['type' => 'email.sent', 'id' => 'evt_x', 'created_at' => now()->toIso8601String(), 'data' => ['id' => 1]]),
            'attempts' => 0,
            'status' => 'pending',
            'created_at' => now(),
        ], $over));

        return WebhookDelivery::latest('id')->first();
    }

    protected function deliver(WebhookDelivery $delivery): void
    {
        (new DeliverWebhook($delivery->id))->handle();
    }

    public function test_a_2xx_marks_delivered_and_resets_the_streak(): void
    {
        Http::fake(['example.com/*' => Http::response('ok', 204)]);
        $this->endpoint->forceFill(['failure_streak' => 3])->save();
        $delivery = $this->delivery();

        $this->deliver($delivery);

        $delivery->refresh();
        $this->assertSame('delivered', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(204, $delivery->response_code);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertSame(0, $this->endpoint->fresh()->failure_streak);
        $this->assertNotNull($this->endpoint->fresh()->last_success_at);
    }

    public function test_a_manual_retry_supersedes_the_job_sleeping_in_its_backoff(): void
    {
        $posts = 0;
        $up = false;
        Http::fake(['example.com/*' => function () use (&$posts, &$up) {
            $posts++;

            return $up ? Http::response('ok', 200) : Http::response('nope', 500);
        }]);
        $delivery = $this->delivery();

        // Attempt 1 fails; that job is released into its 60 s backoff.
        $this->deliver($delivery);
        $sleeping = new DeliverWebhook($delivery->id);

        // The customer fixes their endpoint and presses Retry.
        $up = true;
        Queue::fake();
        DeliverWebhook::retry($delivery->id);
        Queue::pushed(DeliverWebhook::class)->first()->handle();
        $this->assertSame('delivered', $delivery->fresh()->status);

        // The old job wakes up later: it must not post a second time.
        $sleeping->handle();
        $this->assertSame(2, $posts);
    }

    public function test_a_failure_schedules_the_next_attempt_with_backoff(): void
    {
        Http::fake(['example.com/*' => Http::response('nope', 500)]);
        $delivery = $this->delivery();

        $this->deliver($delivery);

        $delivery->refresh();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame('HTTP 500', $delivery->last_error);
        $this->assertEqualsWithDelta(now()->addSeconds(60)->getTimestamp(), $delivery->next_attempt_at->getTimestamp(), 2);
        $this->assertSame(0, $this->endpoint->fresh()->failure_streak, 'the streak counts FINAL failures only');
    }

    public function test_the_last_attempt_fails_the_delivery_and_grows_the_streak(): void
    {
        Http::fake(['example.com/*' => Http::response('nope', 503)]);
        $delivery = $this->delivery(['attempts' => DeliverWebhook::MAX_ATTEMPTS - 1]);

        $this->deliver($delivery);

        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertSame(1, $this->endpoint->fresh()->failure_streak);
        $this->assertTrue($this->endpoint->fresh()->enabled);
        Mail::assertNothingQueued();
    }

    public function test_fifty_consecutive_final_failures_disable_the_endpoint_and_tell_the_owner(): void
    {
        Http::fake(['example.com/*' => Http::response('nope', 503)]);
        $this->endpoint->forceFill(['failure_streak' => WebhookEndpoint::DISABLE_AFTER_FAILURES - 1])->save();
        $delivery = $this->delivery(['attempts' => DeliverWebhook::MAX_ATTEMPTS - 1]);

        $this->deliver($delivery);

        $endpoint = $this->endpoint->fresh();
        $this->assertFalse($endpoint->enabled);
        $this->assertNotNull($endpoint->disabled_at);
        Mail::assertQueued(WebhookEndpointDisabled::class, fn ($m) => $m->endpoint->is($endpoint));
        $this->assertTrue(SecurityEvent::where('user_id', $this->user->id)->where('event', 'webhook.disabled')->exists());

        // Switched off: a queued delivery is failed without an HTTP call and without touching the streak.
        Http::fake();
        $later = $this->delivery();
        $this->deliver($later);
        $this->assertSame('failed', $later->fresh()->status);
        $this->assertSame('endpoint disabled', $later->fresh()->last_error);
        Http::assertNothingSent();
    }

    public function test_a_url_that_now_resolves_privately_is_not_fetched(): void
    {
        Http::fake();
        $this->endpoint->forceFill(['url' => 'https://private.example.com/hooks'])->save();
        $delivery = $this->delivery();

        $this->deliver($delivery);

        Http::assertNothingSent();
        $this->assertSame('pending', $delivery->fresh()->status);
        $this->assertStringStartsWith('unsafe url:', $delivery->fresh()->last_error);
    }

    public function test_a_network_error_counts_as_an_attempt(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $delivery = $this->delivery();

        $this->deliver($delivery);

        $this->assertSame('pending', $delivery->fresh()->status);
        $this->assertSame(1, $delivery->fresh()->attempts);
        $this->assertSame('timed out', $delivery->fresh()->last_error);
    }
}
