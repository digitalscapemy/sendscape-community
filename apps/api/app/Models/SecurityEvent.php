<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the append-only security ledger. Written exclusively through
 * App\Services\SecurityLog, via forceFill - nothing here is fillable, matching
 * Payment and WalletTransaction.
 */
class SecurityEvent extends Model
{
    // Append-only: there is no updated_at column to maintain.
    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'actor_type' => $this->actor_type,
            // The operator's identity is deliberately not exposed to the
            // customer - only the fact that support acted.
            'actor' => $this->actor_type === 'user' ? ($this->actor?->name) : null,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'meta' => $this->meta,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
