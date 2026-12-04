<?php

namespace App\Jobs;

use App\Exceptions\UnsafeUrl;
use App\Mail\WebhookEndpointDisabled;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\PlatformMailer;
use App\Services\SecurityLog;
use App\Support\OutboundUrl;
use App\Support\WebhookSignature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * One delivery attempt. Retries are the ROW's business, not the queue's:
 * `attempts` on webhook_deliveries counts real HTTP attempts, and a failed
 * one releases the job with the next delay from BACKOFF (~26 h across eight
 * attempts). After the last, the delivery is failed and the endpoint's
 * failure streak grows; at DISABLE_AFTER_FAILURES consecutive final failures
 * the endpoint is switched off and the owner told.
 *
 * Every timeout here (5 s connect + 10 s response) stays far below
 * DB_QUEUE_RETRY_AFTER and the worker's --timeout, so a slow endpoint can
 * never make the queue hand this job to a second worker.
 */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const MAX_ATTEMPTS = 8;

    /** Seconds to wait after attempt n (1-based) fails, before attempt n+1. */
    public const BACKOFF = [60, 300, 900, 3600, 7200, 14400, 28800, 43200];

    /** Above MAX_ATTEMPTS: the row's own counter decides, not the queue's. */
    public int $tries = 12;

    public int $timeout = 20;

    /** Lives past the longest backoff chain (~26 h), so a superseded job always sees it. */
    public const GENERATION_TTL_HOURS = 48;

    /**
     * @param  string|null  $generation  Set by a manual retry. A delivery that
     *                                   is retried while an earlier job is
     *                                   still sleeping in its backoff would
     *                                   otherwise have TWO jobs posting it,
     *                                   each with its own retry chain.
     */
    public function __construct(public int $deliveryId, public ?string $generation = null) {}

    public static function generationKey(int $deliveryId): string
    {
        return "webhook-delivery:{$deliveryId}:generation";
    }

    /** Start a new chain for a delivery; every job queued before it stands down. */
    public static function retry(int $deliveryId): void
    {
        $generation = bin2hex(random_bytes(8));
        Cache::put(self::generationKey($deliveryId), $generation, now()->addHours(self::GENERATION_TTL_HOURS));

        static::dispatch($deliveryId, $generation)->onQueue('webhooks');
    }

    public function handle(): void
    {
        $current = Cache::get(self::generationKey($this->deliveryId));
        if ($current !== null && $current !== $this->generation) {
            return; // superseded by a manual retry
        }

        $delivery = WebhookDelivery::with('endpoint')->find($this->deliveryId);

        if (! $delivery || $delivery->status === 'delivered') {
            return;
        }

        $endpoint = $delivery->endpoint;
        if (! $endpoint || ! $endpoint->enabled) {
            // Switched off between queueing and delivery: not a failure of
            // the endpoint, so the streak is untouched.
            $delivery->forceFill(['status' => 'failed', 'last_error' => 'endpoint disabled', 'next_attempt_at' => null])->save();

            return;
        }

        $attempt = $delivery->attempts + 1;
        $started = microtime(true);
        $code = null;

        try {
            // Re-checked on every attempt, and the connection is pinned to
            // the addresses that passed, so DNS cannot rebind in between.
            $addresses = OutboundUrl::assertSafe($endpoint->url);

            $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers = WebhookSignature::headers($endpoint->secret, $body, $delivery->event, $delivery->event_id, $delivery->id);

            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withOptions(OutboundUrl::pinned($endpoint->url, $addresses))
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post($endpoint->url);

            $code = $response->status();
            $ok = $response->successful();
            $error = $ok ? null : "HTTP {$code}";
        } catch (UnsafeUrl $e) {
            $ok = false;
            $error = 'unsafe url: '.$e->getMessage();
        } catch (\Throwable $e) {
            $ok = false;
            $error = mb_substr($e->getMessage(), 0, 250);
        }

        $ms = (int) round((microtime(true) - $started) * 1000);

        if ($ok) {
            $delivery->forceFill([
                'status' => 'delivered', 'attempts' => $attempt, 'response_code' => $code, 'response_ms' => $ms,
                'last_error' => null, 'next_attempt_at' => null, 'delivered_at' => now(),
            ])->save();
            $endpoint->forceFill(['failure_streak' => 0, 'last_success_at' => now()])->save();

            return;
        }

        if ($attempt >= self::MAX_ATTEMPTS) {
            $delivery->forceFill([
                'status' => 'failed', 'attempts' => $attempt, 'response_code' => $code, 'response_ms' => $ms,
                'last_error' => $error, 'next_attempt_at' => null,
            ])->save();
            $this->recordFinalFailure($endpoint);

            return;
        }

        $delay = self::BACKOFF[$attempt - 1] ?? self::BACKOFF[count(self::BACKOFF) - 1];
        $delivery->forceFill([
            'status' => 'pending', 'attempts' => $attempt, 'response_code' => $code, 'response_ms' => $ms,
            'last_error' => $error, 'next_attempt_at' => now()->addSeconds($delay),
        ])->save();

        $this->release($delay);
    }

    protected function recordFinalFailure(WebhookEndpoint $endpoint): void
    {
        $endpoint->forceFill([
            'failure_streak' => $endpoint->failure_streak + 1,
            'last_failure_at' => now(),
        ])->save();

        if ($endpoint->enabled && $endpoint->failure_streak >= WebhookEndpoint::DISABLE_AFTER_FAILURES) {
            $endpoint->forceFill(['enabled' => false, 'disabled_at' => now()])->save();

            Log::warning('webhooks: endpoint disabled after consecutive failures', [
                'endpoint' => $endpoint->id, 'user' => $endpoint->user_id, 'url' => $endpoint->url,
            ]);

            $user = $endpoint->user;
            if ($user) {
                app(SecurityLog::class)->record('webhook.disabled', $user, ['url' => $endpoint->url]);
                app(PlatformMailer::class)->send(
                    $user,
                    'webhooks.endpoint_disabled',
                    new WebhookEndpointDisabled($endpoint),
                    "webhook.disabled:{$endpoint->id}:".now()->toDateString(),
                );
            }
        }
    }

    /** The job itself blew up (not the endpoint): leave a trace, keep the streak. */
    public function failed(?\Throwable $e): void
    {
        WebhookDelivery::whereKey($this->deliveryId)->where('status', 'pending')->update([
            'status' => 'failed',
            'last_error' => 'delivery job failed: '.mb_substr($e?->getMessage() ?? 'unknown error', 0, 200),
            'next_attempt_at' => null,
        ]);
        Log::error('DeliverWebhook failed', ['delivery' => $this->deliveryId, 'error' => $e?->getMessage()]);
    }
}
