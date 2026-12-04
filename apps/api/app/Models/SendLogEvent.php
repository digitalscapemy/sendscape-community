<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One handled SES event for a message - the timeline behind the send-log
 * drawer. Rows are only ever written through record(): insertOrIgnore on
 * (send_log_id, dedupe), so a redelivered SNS message, or the identity
 * notification and the configuration-set event for the same Delivery, cannot
 * produce a second row. Callers gate side effects (counters, webhooks) on
 * the boolean it returns.
 */
class SendLogEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['delivered', 'delayed', 'bounced', 'complained', 'rejected', 'opened', 'clicked'];

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload  Public-safe detail (delay type, link, bot flag...).
     * @return bool true when a row was inserted - the first time this event was seen.
     */
    public static function record(SendLog $log, string $type, string $dedupe, ?string $recipient = null, array $payload = [], ?string $occurredAt = null): bool
    {
        $inserted = static::query()->insertOrIgnore([
            'send_log_id' => $log->id,
            'user_id' => $log->user_id,
            'type' => $type,
            'recipient' => $recipient,
            'payload' => $payload ? json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'dedupe' => sha1($type.'|'.$dedupe),
            'occurred_at' => self::at($occurredAt),
            'created_at' => now(),
        ]);

        return $inserted === 1;
    }

    /**
     * SES timestamps are ISO-8601 UTC ("...Z"); the database holds naive
     * app-time (MYT) strings, and Eloquent formats a Carbon in ITS OWN zone,
     * so the instant must be moved into app time before it is stored.
     */
    public static function at(?string $iso): Carbon
    {
        return ($iso ? Carbon::parse($iso) : now())->setTimezone(config('app.timezone'));
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'type' => $this->type,
            'recipient' => $this->recipient,
            'occurred_at' => $this->occurred_at?->toIso8601String(),
            'detail' => $this->payload ?? [],
        ];
    }

    public function sendLog(): BelongsTo
    {
        return $this->belongsTo(SendLog::class);
    }
}
