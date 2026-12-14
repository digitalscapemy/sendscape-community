<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per (API key, Idempotency-Key) for 24 hours. Written only through
 * claim() / complete() / release() - never mass-assigned.
 */
class IdempotencyKey extends Model
{
    public const TTL_HOURS = 24;

    public const MAX_KEY_LENGTH = 256;

    /**
     * An in_progress row older than this belongs to a request that died
     * mid-flight. It must outlast the slowest LIVE request - a batch runs
     * under set_time_limit(120), a send fetching attachments can take as long
     * - or a client retry reclaims the key while the first request is still
     * sending and every message goes out twice. 15 minutes: well past the
     * request time limit and any stall on a slow attachment fetch or a busy
     * provider, at the cost of a crashed request's key answering 409 a
     * little longer.
     */
    public const STALE_IN_PROGRESS_SECONDS = 900;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'response_body' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    public function sendLog(): BelongsTo
    {
        return $this->belongsTo(SendLog::class);
    }

    /**
     * Claim the key for this request, or learn what happened to it.
     *
     * insertOrIgnore on the unique index is the whole race: the winner gets
     * the row, the loser reads it. Never firstOrCreate - on Postgres a unique
     * violation inside a transaction poisons the transaction (the same rule
     * QuotaCounter and PlatformMailer follow).
     *
     * @return array{0: 'claimed'|'replay'|'in_progress'|'mismatch', 1: ?self}
     */
    public static function claim(ApiKey $key, string $keyHash, string $requestHash): array
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $inserted = static::insertOrIgnore([
                'api_key_id' => $key->id,
                'key_hash' => $keyHash,
                'request_hash' => $requestHash,
                'status' => 'in_progress',
                'expires_at' => now()->addHours(self::TTL_HOURS),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = static::where('api_key_id', $key->id)->where('key_hash', $keyHash)->first();

            if ($inserted === 1 && $row) {
                return ['claimed', $row];
            }

            if (! $row) {
                continue; // lost a race with a delete - one more try
            }

            $stale = $row->status === 'in_progress'
                && $row->updated_at !== null
                && $row->updated_at->lt(now()->subSeconds(self::STALE_IN_PROGRESS_SECONDS));

            if ($row->expires_at->isPast() || $stale) {
                $row->delete();

                continue;
            }

            if ($row->request_hash !== $requestHash) {
                return ['mismatch', $row];
            }

            return [$row->status === 'in_progress' ? 'in_progress' : 'replay', $row];
        }

        // Two rounds without a claim: report busy rather than risk a double send.
        return ['in_progress', null];
    }

    /** The request produced a durable verdict (2xx or a validation 422): keep it for replays. */
    public function complete(int $status, ?array $body, ?int $sendLogId): void
    {
        $this->forceFill([
            'status' => 'completed',
            'response_status' => $status,
            'response_body' => $body,
            'send_log_id' => $sendLogId,
        ])->save();
    }

    /** The verdict was about a moment (429, 5xx, a pause): let the key be retried. */
    public function release(): void
    {
        $this->delete();
    }
}
