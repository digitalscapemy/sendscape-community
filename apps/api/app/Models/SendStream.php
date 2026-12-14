<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A detected blast through the transactional doors. Written by
 * App\Services\BulkGate and the sends:bulk-watch sweep.
 *
 * watch     seen, alert only (proven or fast-lane account)
 * staged    sends of this stream go out in waves
 * passed    every wave was clean; the rest goes at once
 * held      a wave broke a rule; matching sends wait (queued) for an operator
 * released  an operator let it through
 * cancelled an operator stopped it; its queued sends were refused
 * ended     quiet for bulk.idle_minutes
 */
class SendStream extends Model
{
    public const ACTIVE = ['watch', 'staged', 'passed', 'held'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'stage' => 'integer',
            'sent' => 'integer',
            'stage_completed_at' => 'datetime',
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function matches(?string $fingerprint): bool
    {
        return $this->fingerprint === null || $this->fingerprint === $fingerprint;
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name, 'email' => $this->user->email] : null,
            'scope' => $this->fingerprint === null ? 'account' : 'subject',
            'subject_sample' => $this->subject_sample,
            'status' => $this->status,
            'wave' => $this->stage + 1,
            'sent' => $this->sent,
            'reason' => $this->reason,
            'details' => $this->details,
            'started_at' => $this->started_at?->toIso8601String(),
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
