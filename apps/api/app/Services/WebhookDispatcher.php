<?php

namespace App\Services;

use App\Jobs\DeliverWebhook;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\AccountTime;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fans an event out to the account's webhook endpoints.
 *
 * Explicit service, not a Laravel Event (house style - SecurityLog,
 * QuotaAlerts, DomainAlerts): the call sites in SendCore, SuppressionService
 * and SuppressionController are the complete list of places an event can
 * originate, readable by grep. Contract for every caller:
 *
 *   - never throws (a webhook must not break the send it describes)
 *   - does no HTTP inline (insert + queue only - the worker also carries
 *     billing mail, and the delivery job lives on its own `webhooks` queue)
 *   - $data is the public shape (SendLog/Suppression::presentPublic()), never
 *     user_id or domain_id; the envelope wraps it as {type, id, created_at, data}
 *   - $dedupe, when given, derives the event id, so a repeated emit (SNS is
 *     at-least-once) hits the unique index and is a no-op
 *
 * Registered as a singleton with a short per-user memo: emit() runs on every
 * send, including each recipient of a broadcast chunk, and an account with no
 * endpoints must cost nothing.
 */
class WebhookDispatcher
{
    /** How long an account's endpoint set is remembered between emits. */
    public const MEMO_SECONDS = 5;

    /** @var array<int, array{0: float, 1: list<WebhookEndpoint>}> */
    protected array $memo = [];

    public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
    {
        $this->emitTo($event, $user, $data, $dedupe, null);
    }

    /**
     * emit() limited to some of the account's endpoints - a domain's inbound
     * settings pick which endpoints hear its email.received events. Null =
     * every subscribed endpoint (emit()'s behaviour). Same contract.
     *
     * @param  list<int>|null  $endpointIds
     */
    public function emitTo(string $event, User $user, array $data, ?string $dedupe, ?array $endpointIds): void
    {
        try {
            $targets = array_values(array_filter(
                $this->endpointsFor($user),
                fn (WebhookEndpoint $endpoint) => $endpoint->subscribedTo($event)
                    && ($endpointIds === null || in_array($endpoint->id, $endpointIds, true)),
            ));

            if ($targets === []) {
                return;
            }

            $eventId = $dedupe !== null
                ? 'evt_'.substr(hash('sha256', $dedupe), 0, 26)
                : 'evt_'.strtolower((string) Str::ulid());

            $payload = json_encode([
                'type' => $event,
                'id' => $eventId,
                'created_at' => AccountTime::iso(now(), $user->id),
                'data' => $data,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            foreach ($targets as $endpoint) {
                $inserted = WebhookDelivery::insertOrIgnore([
                    'endpoint_id' => $endpoint->id,
                    'event' => $event,
                    'event_id' => $eventId,
                    // email.received carries an inbound_emails id, not a send log's.
                    'send_log_id' => str_starts_with($event, 'email.') && $event !== 'email.received' ? ($data['id'] ?? null) : null,
                    'payload' => $payload,
                    'attempts' => 0,
                    'status' => 'pending',
                    'created_at' => now(),
                ]);

                if ($inserted === 1) {
                    $id = WebhookDelivery::where('endpoint_id', $endpoint->id)->where('event_id', $eventId)->value('id');
                    DeliverWebhook::dispatch((int) $id)->onQueue('webhooks');
                }
            }
        } catch (\Throwable $e) {
            Log::warning('webhooks: emit failed', ['event' => $event, 'user' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** Drop the memo (tests, and anything that just changed an endpoint set). */
    public function forget(?int $userId = null): void
    {
        if ($userId === null) {
            $this->memo = [];
        } else {
            unset($this->memo[$userId]);
        }
    }

    /** @return list<WebhookEndpoint> */
    protected function endpointsFor(User $user): array
    {
        $entry = $this->memo[$user->id] ?? null;

        if ($entry === null || $entry[0] < microtime(true)) {
            $entry = [
                microtime(true) + self::MEMO_SECONDS,
                $user->webhookEndpoints()->where('enabled', true)->get()->all(),
            ];
            $this->memo[$user->id] = $entry;
        }

        return $entry[1];
    }
}
