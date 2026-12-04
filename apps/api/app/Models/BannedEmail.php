<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A permanently refused signup address. Holds only a hash of the normalised
 * address plus a masked hint - see the migration. Written exclusively through
 * App\Services\EmailBans.
 */
class BannedEmail extends Model
{
    protected $fillable = [];

    public function bannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'banned_by');
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'email_hint' => $this->email_hint,
            'reason' => $this->reason,
            'banned_by' => $this->bannedBy?->only(['id', 'name']),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
