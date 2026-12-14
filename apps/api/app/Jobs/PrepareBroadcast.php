<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Snapshot the broadcast's audience into broadcast_recipients, then hand off
 * to the chunked sender. Idempotent: the unique (broadcast_id, email) index
 * makes a retried snapshot a no-op for rows that already exist.
 */
class PrepareBroadcast implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Real exceptions before the job fails; a killed worker is not one. */
    public int $maxExceptions = 3;

    public function __construct(public int $broadcastId) {}

    /** Idempotent, so a restart mid-snapshot just runs it again. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(): void
    {
        $broadcast = Broadcast::find($this->broadcastId);
        if (! $broadcast || $broadcast->status !== 'sending') {
            return;
        }

        $now = now();
        $broadcast->audienceQuery()
            ->select('contacts.id', 'contacts.email')
            ->chunkById(500, function ($contacts) use ($broadcast, $now) {
                BroadcastRecipient::insertOrIgnore(
                    $contacts->map(fn ($c) => [
                        'broadcast_id' => $broadcast->id,
                        'contact_id' => $c->id,
                        'email' => $c->email,
                        'status' => 'pending',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all(),
                );
            });

        $broadcast->forceFill(['total_recipients' => $broadcast->recipients()->count()])->save();

        SendBroadcastChunk::restart($broadcast->id);
    }

    public function failed(?\Throwable $e): void
    {
        // Nothing may stick in `sending` forever with no worker progress.
        Broadcast::whereKey($this->broadcastId)->where('status', 'sending')->update([
            'status' => 'failed',
            // Customer-visible; the exception text stays in the log below.
            'error' => 'Could not prepare the audience. Try again, or contact support if it keeps happening.',
        ]);
        Log::error('PrepareBroadcast failed', ['broadcast' => $this->broadcastId, 'error' => $e?->getMessage()]);
    }
}
