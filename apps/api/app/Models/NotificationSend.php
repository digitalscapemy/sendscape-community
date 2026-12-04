<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only ledger of platform notifications already delivered to a user.
 *
 * Written exclusively through PlatformMailer::claim() via insertOrIgnore, so
 * the unique (user_id, event_key, dedupe_key) index does the deduplication
 * atomically. Nothing updates a row; nothing should read one except the claim.
 */
class NotificationSend extends Model
{
    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
