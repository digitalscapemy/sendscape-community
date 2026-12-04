<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\DnsLookup;
use App\Services\WebhookDispatcher;
use App\Support\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Queue runs sync in tests, so emit() delivers inline against Http::fake(). */
class WebhookDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    protected function dispatcher(): WebhookDispatcher
    {
        return app(WebhookDispatcher::class);
    }

    public function test_only_enabled_endpoints_subscribed_to_the_event_get_a_delivery(): void
    {
        $user = User::factory()->create();
        [$sent, $secret] = WebhookEndpoint::mint($user, 'https://example.com/sent', ['email.sent']);
        WebhookEndpoint::mint($user, 'https://example.com/bounced', ['email.bounced']);
        [$off] = WebhookEndpoint::mint($user, 'https://example.com/off', ['email.sent']);
        $off->forceFill(['enabled' => false])->save();
        WebhookEndpoint::mint(User::factory()->create(), 'https://example.com/other', ['email.sent']);
        $this->dispatcher()->forget();

        $this->dispatcher()->emit('email.sent', $user, ['id' => 7, 'status' => 'accepted'], 'email.sent:7');

        $this->assertSame(1, WebhookDelivery::count());
        $delivery = WebhookDelivery::first();
        $this->assertSame($sent->id, $delivery->endpoint_id);
        $this->assertSame('delivered', $delivery->status);
        $this->assertSame(7, $delivery->send_log_id);
        $this->assertSame('email.sent', $delivery->payload['type']);
        $this->assertSame(7, $delivery->payload['data']['id']);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($secret, $delivery) {
            return $request->url() === 'https://example.com/sent'
                && $request->hasHeader('Sendscape-Event', 'email.sent')
                && $request->hasHeader('Sendscape-Delivery-Id', (string) $delivery->id)
                && $request->header('User-Agent')[0] === WebhookSignature::USER_AGENT
                && WebhookSignature::verify($secret, $request->body(), $request->header('Sendscape-Timestamp')[0], $request->header('Sendscape-Signature')[0]);
        });
    }

    public function test_the_same_dedupe_key_is_a_no_op_and_no_endpoints_costs_nothing(): void
    {
        $user = User::factory()->create();
        WebhookEndpoint::mint($user, 'https://example.com/sent', ['email.sent']);
        $this->dispatcher()->forget();

        $this->dispatcher()->emit('email.sent', $user, ['id' => 1], 'email.sent:1');
        $this->dispatcher()->emit('email.sent', $user, ['id' => 1], 'email.sent:1');
        $this->dispatcher()->emit('email.sent', $user, ['id' => 2], null);
        $this->dispatcher()->emit('email.sent', $user, ['id' => 3], null);

        $this->assertSame(3, WebhookDelivery::count());
        Http::assertSentCount(3);

        Http::fake();
        $this->dispatcher()->emit('email.sent', User::factory()->create(), ['id' => 9]);
        Http::assertNothingSent();
    }

    public function test_the_memo_expires_so_a_new_endpoint_is_seen(): void
    {
        $user = User::factory()->create();
        $this->dispatcher()->emit('email.sent', $user, ['id' => 1]); // memoises "no endpoints"
        WebhookEndpoint::mint($user, 'https://example.com/sent', ['email.sent']);

        $this->dispatcher()->emit('email.sent', $user, ['id' => 2]);
        $this->assertSame(0, WebhookDelivery::count(), 'within the memo window');

        $this->dispatcher()->forget($user->id);
        $this->dispatcher()->emit('email.sent', $user, ['id' => 3]);
        $this->assertSame(1, WebhookDelivery::count());
    }
}
