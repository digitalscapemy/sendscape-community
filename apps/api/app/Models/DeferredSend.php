<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message waiting for room under its region's SES limits. Written and
 * read only by SendCore::defer() / SendCore::deliverDeferred(); the payload
 * is the exact provider call, encrypted at rest (it carries content).
 */
class DeferredSend extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'quota_reserved' => 'boolean',
            'units' => 'integer',
            'attempts' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sendLog(): BelongsTo
    {
        return $this->belongsTo(SendLog::class);
    }
}
