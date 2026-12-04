<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only proof of agreement. Written only through
 * App\Services\PolicyAcceptances; nothing is fillable and nothing updates it.
 */
class PolicyAcceptance extends Model
{
    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'policy' => $this->policy,
            'version' => $this->version,
            'context' => $this->context,
            'domain' => $this->domain,
            'actor' => $this->actor?->name,
            'ip' => $this->ip,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
