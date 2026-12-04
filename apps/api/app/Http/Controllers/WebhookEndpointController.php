<?php

namespace App\Http\Controllers;

use App\Exceptions\UnsafeUrl;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\SecurityLog;
use App\Services\WebhookDispatcher;
use App\Support\OutboundUrl;
use App\Support\WebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customer webhook endpoints. Same conventions as ApiKeyController: the
 * secret is returned exactly once (on create and on rotate), ownership is a
 * 403, every change is a security-ledger row.
 */
class WebhookEndpointController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $endpoints = $request->account()->webhookEndpoints()->latest()->get()->map->present();

        return response()->json(['data' => $endpoints]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $request->account();

        $data = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', Rule::in(WebhookEndpoint::EVENTS)],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $this->assertUrlAllowed($data['url']);

        abort_if(
            $account->webhookEndpoints()->count() >= $account->webhook_limit,
            422,
            "This plan allows {$account->webhook_limit} webhook endpoint(s). Remove one or upgrade to add more."
        );

        [$endpoint, $secret] = WebhookEndpoint::mint($account, $data['url'], $data['events'], $data['description'] ?? null);

        app(WebhookDispatcher::class)->forget($account->id);
        app(SecurityLog::class)->record('webhook.created', $account, ['url' => $endpoint->url]);

        // The secret is returned exactly once.
        return response()->json(['data' => $endpoint->present(), 'secret' => $secret], 201);
    }

    public function update(Request $request, WebhookEndpoint $endpoint): JsonResponse
    {
        $this->authorizeEndpoint($request, $endpoint);

        $data = $request->validate([
            'url' => ['sometimes', 'required', 'string', 'max:2048'],
            'events' => ['sometimes', 'required', 'array', 'min:1'],
            'events.*' => ['required', 'string', Rule::in(WebhookEndpoint::EVENTS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('url', $data) && $data['url'] !== $endpoint->url) {
            $this->assertUrlAllowed($data['url']);
        }

        if (array_key_exists('events', $data)) {
            $data['events'] = array_values(array_unique($data['events']));
        }

        // Re-enabling is a fresh start: the streak that switched it off is gone.
        if (($data['enabled'] ?? false) === true && ! $endpoint->enabled) {
            $endpoint->forceFill(['failure_streak' => 0, 'disabled_at' => null]);
        }

        $endpoint->fill($data)->save();

        app(WebhookDispatcher::class)->forget($request->account()->id);
        app(SecurityLog::class)->record('webhook.updated', $request->account(), [
            'url' => $endpoint->url,
            'changed' => array_keys($data),
        ]);

        return response()->json(['data' => $endpoint->fresh()->present()]);
    }

    public function destroy(Request $request, WebhookEndpoint $endpoint): JsonResponse
    {
        $this->authorizeEndpoint($request, $endpoint);

        $url = $endpoint->url;
        $endpoint->delete(); // deliveries cascade

        app(WebhookDispatcher::class)->forget($request->account()->id);
        app(SecurityLog::class)->record('webhook.deleted', $request->account(), ['url' => $url]);

        return response()->json(['data' => true]);
    }

    /**
     * A synchronous webhook.test event, so the customer can see their
     * endpoint answer without sending mail. No delivery row, no streak.
     */
    public function test(Request $request, WebhookEndpoint $endpoint): JsonResponse
    {
        $this->authorizeEndpoint($request, $endpoint);

        try {
            $addresses = OutboundUrl::assertSafe($endpoint->url);
        } catch (UnsafeUrl $e) {
            return response()->json(['data' => ['ok' => false, 'status_code' => null, 'response_ms' => 0, 'error' => $e->getMessage()]]);
        }

        $eventId = 'evt_test_'.strtolower((string) Str::ulid());
        $body = (string) json_encode([
            'type' => 'webhook.test',
            'id' => $eventId,
            'created_at' => now()->toIso8601String(),
            'data' => ['message' => 'Hello from Sendscape. This endpoint is reachable and the signature can be verified.'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $started = microtime(true);
        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withoutRedirecting()
                // Pinned to the vetted addresses - no second lookup to rebind.
                ->withOptions(OutboundUrl::pinned($endpoint->url, $addresses))
                ->withHeaders(WebhookSignature::headers($endpoint->secret, $body, 'webhook.test', $eventId, 0))
                ->withBody($body, 'application/json')
                ->post($endpoint->url);

            $result = [
                'ok' => $response->successful(),
                'status_code' => $response->status(),
                'error' => $response->successful() ? null : "HTTP {$response->status()}",
            ];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'status_code' => null, 'error' => mb_substr($e->getMessage(), 0, 250)];
        }

        $result['response_ms'] = (int) round((microtime(true) - $started) * 1000);

        return response()->json(['data' => $result]);
    }

    public function rotateSecret(Request $request, WebhookEndpoint $endpoint): JsonResponse
    {
        $this->authorizeEndpoint($request, $endpoint);

        $secret = $endpoint->rotateSecret();

        app(SecurityLog::class)->record('webhook.secret_rotated', $request->account(), ['url' => $endpoint->url]);

        return response()->json(['data' => $endpoint->present(), 'secret' => $secret]);
    }

    public function deliveries(Request $request, WebhookEndpoint $endpoint): JsonResponse
    {
        $this->authorizeEndpoint($request, $endpoint);

        $request->validate(['status' => ['nullable', Rule::in(['pending', 'delivered', 'failed'])]]);

        $page = $endpoint->deliveries()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest('id')
            ->paginate(50);

        return response()->json($page->through(fn (WebhookDelivery $d) => $d->present()));
    }

    /** Requeue a failed (or stuck) delivery from attempt one. */
    public function retry(Request $request, WebhookEndpoint $endpoint, WebhookDelivery $delivery): JsonResponse
    {
        $this->authorizeEndpoint($request, $endpoint);
        abort_unless($delivery->endpoint_id === $endpoint->id, 404);
        abort_if($delivery->status === 'delivered', 422, 'This delivery already succeeded.');
        abort_unless($endpoint->enabled, 422, 'Enable the endpoint first.');

        $delivery->forceFill(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null])->save();

        DeliverWebhook::retry($delivery->id);

        return response()->json(['data' => $delivery->fresh()->present()]);
    }

    protected function authorizeEndpoint(Request $request, WebhookEndpoint $endpoint): void
    {
        abort_unless($endpoint->user_id === $request->account()->id, 404);
    }

    /** Dashboard convention: a field error on `url`, so the form shows it in place. */
    protected function assertUrlAllowed(string $url): void
    {
        try {
            OutboundUrl::assertSafe($url);
        } catch (UnsafeUrl $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }
    }
}
