<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One delivery attempt record per (endpoint, event). Inserted by
 * WebhookDispatcher (insertOrIgnore on the unique), updated only by
 * DeliverWebhook - never mass-assigned.
 */
class WebhookDelivery extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'response_code' => 'integer',
            'response_ms' => 'integer',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id');
    }

    public function sendLog(): BelongsTo
    {
        return $this->belongsTo(SendLog::class);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'event_id' => $this->event_id,
            'status' => $this->status,
            'attempts' => (int) $this->attempts,
            'response_code' => $this->response_code,
            'response_ms' => $this->response_ms,
            'last_error' => $this->last_error,
            'next_attempt_at' => $this->next_attempt_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'payload' => $this->payload,
        ];
    }
}
