<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A domain (and all its subdomains) refused EITHER for signup addresses
 * (kind=email) OR as a sending domain (kind=sending) - two separate lists.
 * Written exclusively through App\Services\DomainBlocklist.
 */
class BlockedDomain extends Model
{
    protected $fillable = [];

    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'domain' => $this->domain,
            'reason' => $this->reason,
            'blocked_by' => $this->blockedBy?->only(['id', 'name']),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
