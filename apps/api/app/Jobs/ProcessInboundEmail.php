<?php

namespace App\Jobs;

use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\InboundEmail;
use App\Models\QuotaCounter;
use App\Services\InboundStorage;
use App\Services\QuotaAlerts;
use App\Services\WebhookDispatcher;
use App\Support\InboundMime;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * One SES "Received" notification (receipt rule S3 action + SNS) -> rows.
 *
 *   recipients -> customer domains with receiving on (exact root match)
 *   none       -> delete the landing object, done (nobody's mail)
 *   per domain -> its own accepted-address rule, virus verdict, quota
 *              -> one inbound_emails row
 *   kept       -> archived ONCE (the .eml + each attachment as its own object)
 *                 under inbound/ on S3 - or Cloudflare R2 when connected - and
 *                 the raw/ landing object deleted
 *   then       -> email.received to the endpoints each domain picked
 *
 * Idempotent: SNS is at-least-once, and the (ses_message_id, domain_id)
 * unique index means a redelivery inserts nothing - the quota reservation and
 * the webhook only follow a row that was just inserted. A redelivery that
 * finds every row already there stops before touching storage (the landing
 * object may be gone by then).
 *
 * A received message counts one unit against the account's ordinary
 * daily/monthly quota, the same pool as sending (the way Resend counts
 * receiving). Over quota, the message is dropped with a row saying so.
 */
class ProcessInboundEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    /** @param  array<string, mixed>  $notification  the SNS Message, decoded */
    public function __construct(public array $notification) {}

    public function handle(QuotaAlerts $quotaAlerts, WebhookDispatcher $webhooks, InboundStorage $storage): void
    {
        $mail = $this->notification['mail'] ?? [];
        $receipt = $this->notification['receipt'] ?? [];
        $sesId = (string) ($mail['messageId'] ?? '');
        $key = $receipt['action']['objectKey'] ?? null;

        if ($sesId === '' || ! is_string($key) || $key === '' || ! preg_match('/^[A-Za-z0-9._\-]+$/', $sesId)) {
            Log::warning('inbound: notification without a usable message id or S3 key', ['mail' => $mail['messageId'] ?? null]);

            return;
        }

        $byDomain = $this->recipientsByDomain((array) ($receipt['recipients'] ?? $mail['destination'] ?? []));

        $domains = $byDomain === [] ? collect() : Domain::whereIn('domain', array_keys($byDomain))
            ->where('inbound_enabled', true)
            ->with('user')
            ->get();

        if ($domains->isEmpty()) {
            $this->deleteLanding($storage, $key);

            return;
        }

        // Every row already there and stored: a plain redelivery, nothing to do
        // (the landing object may already be gone). Rows without storage mean
        // an earlier run died half-way - carry on and finish them.
        $rows = InboundEmail::where('ses_message_id', $sesId)->whereIn('domain_id', $domains->pluck('id'));
        if ((clone $rows)->count() === $domains->count()
            && ! (clone $rows)->where('status', 'received')->whereNull('storage_key')->exists()) {
            return;
        }

        $raw = rescue(fn () => $storage->landing()->get($key), null, false);

        if (! is_string($raw)) {
            // The rule writes the object before it notifies, so a miss is an
            // AWS hiccup - retried by the queue.
            throw new \RuntimeException("inbound: landing object {$key} not readable");
        }

        $parsed = InboundMime::parse($raw);
        $receivedAt = isset($receipt['timestamp']) ? Carbon::parse($receipt['timestamp'])->setTimezone(config('app.timezone')) : now();

        foreach ($domains as $domain) {
            $user = $domain->user;

            if ($user === null) {
                continue;
            }

            $recipients = $byDomain[$domain->domain];
            $accepted = array_values(array_filter($recipients, fn (string $r) => $domain->acceptsInboundAddress($r)));

            $dropReason = match (true) {
                $user->isSuspended() => 'account_suspended',
                ($receipt['virusVerdict']['status'] ?? null) === 'FAIL' => 'virus',
                $accepted === [] => 'address_not_accepted',
                default => null,
            };

            $row = [
                'user_id' => $user->id,
                'domain_id' => $domain->id,
                'domain' => $domain->domain,
                'ses_message_id' => $sesId,
                'message_id' => $parsed['message_id'],
                'status' => $dropReason ? 'dropped' : 'received',
                'drop_reason' => $dropReason,
                'from_address' => $parsed['from_address'] ?? (strtolower((string) ($mail['source'] ?? '')) ?: null),
                'from_name' => $parsed['from_name'],
                'to' => json_encode($parsed['to']),
                'cc' => json_encode($parsed['cc']),
                'reply_to' => json_encode($parsed['reply_to']),
                'recipients' => json_encode($accepted ?: $recipients),
                'subject' => $parsed['subject'],
                // A dropped message keeps who/what/when, never the content.
                'text_body' => $dropReason ? null : $parsed['text_body'],
                'html_body' => $dropReason ? null : $parsed['html_body'],
                'body_truncated' => ! $dropReason && $parsed['body_truncated'],
                'headers' => $dropReason ? null : json_encode($parsed['headers']),
                'attachments' => json_encode($parsed['attachments']),
                'size_bytes' => strlen($raw),
                'spam_verdict' => $receipt['spamVerdict']['status'] ?? null,
                'virus_verdict' => $receipt['virusVerdict']['status'] ?? null,
                'spf_verdict' => $receipt['spfVerdict']['status'] ?? null,
                'dkim_verdict' => $receipt['dkimVerdict']['status'] ?? null,
                'dmarc_verdict' => $receipt['dmarcVerdict']['status'] ?? null,
                'received_at' => $receivedAt,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (InboundEmail::insertOrIgnore($row) !== 1 || $dropReason) {
                continue;
            }

            $email = InboundEmail::where('ses_message_id', $sesId)->where('domain_id', $domain->id)->first();

            try {
                QuotaCounter::reserve($user, $user->effectiveDailyLimit(), $user->effectiveMonthlyLimit());
            } catch (SendRejected $e) {
                $email->update([
                    'status' => 'dropped',
                    'drop_reason' => 'quota_exceeded',
                    'text_body' => null,
                    'html_body' => null,
                    'headers' => null,
                    'body_truncated' => false,
                ]);
                $quotaAlerts->afterRejection($user, $e);

                continue;
            }

            $quotaAlerts->afterSend($user);
        }

        // Kept = received and not stored yet: this run's rows, plus any an
        // earlier, interrupted run inserted (their quota is already counted).
        $kept = InboundEmail::where('ses_message_id', $sesId)
            ->whereIn('domain_id', $domains->pluck('id'))
            ->where('status', 'received')
            ->whereNull('storage_key')
            ->get();

        if ($kept->isEmpty()) {
            if (! InboundEmail::where('storage_key', $key)->exists()) {
                $this->deleteLanding($storage, $key);
            }

            return;
        }

        [$where, $storageKey] = $this->store($storage, $sesId, $key, $raw, $parsed['attachment_contents']);

        InboundEmail::whereIn('id', $kept->pluck('id'))->update(['storage' => $where, 'storage_key' => $storageKey]);

        foreach ($kept as $email) {
            $email->forceFill(['storage' => $where, 'storage_key' => $storageKey]);
            $domain = $domains->firstWhere('id', $email->domain_id);

            $webhooks->emitTo(
                'email.received',
                $domain->user,
                $email->presentPublic(bodyLimit: InboundEmail::WEBHOOK_BODY_LIMIT, withUrls: true),
                'email.received:'.$email->id,
                $domain->inbound_endpoint_ids === null ? null : array_map('intval', $domain->inbound_endpoint_ids),
            );
        }
    }

    /**
     * Archive the message (InboundStorage::archive - S3, or R2 when
     * connected) so every file gets its own directly-linkable object. If that
     * fails the message stays on its landing key, still served - receiving
     * must not fail over an archive hiccup.
     *
     * @param  list<array{content: string, content_type: string}>  $attachments
     * @return array{0: string, 1: string} [storage, key]
     */
    protected function store(InboundStorage $storage, string $sesId, string $landingKey, string $raw, array $attachments): array
    {
        try {
            return $storage->archive($sesId, $landingKey, $raw, $attachments);
        } catch (\Throwable $e) {
            Log::warning('inbound: archive failed, keeping the message on its landing key', ['ses' => $sesId, 'error' => $e->getMessage()]);

            return ['s3', $landingKey];
        }
    }

    /**
     * Envelope recipients grouped by their (lowercased) domain.
     *
     * @param  list<mixed>  $recipients
     * @return array<string, list<string>>
     */
    protected function recipientsByDomain(array $recipients): array
    {
        $out = [];

        foreach ($recipients as $recipient) {
            $address = strtolower(trim((string) $recipient));
            $at = strrpos($address, '@');

            if ($at === false || $at === 0) {
                continue;
            }

            $out[substr($address, $at + 1)][] = $address;
        }

        return array_map(fn ($list) => array_values(array_unique($list)), $out);
    }

    protected function deleteLanding(InboundStorage $storage, string $key): void
    {
        try {
            $storage->landing()->delete($key);
        } catch (\Throwable $e) {
            Log::warning('inbound: could not delete landing object', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }
}
