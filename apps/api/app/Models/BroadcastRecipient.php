<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BroadcastRecipient extends Model
{
    protected $fillable = [
        'broadcast_id', 'contact_id', 'email', 'status', 'send_log_id', 'error',
    ];

    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(Broadcast::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function sendLog(): BelongsTo
    {
        return $this->belongsTo(SendLog::class);
    }

    /**
     * The status shown to customers: delivery lifecycle from the linked send
     * log once one exists (accepted/delivered/bounced/complained), otherwise
     * the fan-out outcome (pending/failed/skipped).
     */
    public function mergedStatus(): string
    {
        // `sending` is the fan-out's claim for the length of one SES call
        // (SendBroadcastChunk); to the customer it is still waiting.
        return $this->sendLog?->status ?? ($this->status === 'sending' ? 'pending' : $this->status);
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'status' => $this->mergedStatus(),
            'error' => $this->error ?? $this->sendLog?->error,
        ];
    }
}
