<?php

namespace App\Jobs;

use App\Models\DeferredSend;
use App\Services\SendCore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Hands one queued message to SES once its region has room. While the
 * region is still full the job releases itself and comes back; after
 * SendCore::DEFER_MAX_HOURS the message is failed (quota refunded,
 * email.failed) rather than kept forever.
 */
class DeliverDeferredSend implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;

    /**
     * Releases while the region is full are not exceptions and do not count;
     * a job that keeps THROWING stops after this many instead of retrying
     * until retryUntil() (failed() then expires it, quota refunded).
     */
    public int $maxExceptions = 3;

    public function __construct(public int $deferredId) {}

    /** Releases while waiting are not failures; the wall clock is the limit. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(SendCore::DEFER_MAX_HOURS + 1);
    }

    public function handle(SendCore $core): void
    {
        $deferred = DeferredSend::find($this->deferredId);
        if (! $deferred) {
            return; // Delivered or purged already.
        }

        // A fast-lane worker waits in-process for a per-second slot (up to
        // SendCore::FAST_LANE_WAIT_MS) instead of releasing the job back to
        // the database every few seconds, so a backlog costs one wait per
        // slot, not one job round-trip per queued message.
        // The in-flight claim lives on the SendLog row itself (queued ->
        // sending, taken in SendCore::deliverDeferred right before the
        // provider call): a worker killed while waiting for a BulkGate wave
        // or a fast-lane slot leaves the row `queued` and is simply retried;
        // one killed mid hand-off leaves it `sending` and is interrupted.
        $wait = $core->deliverDeferred($deferred, $this->queue === SendCore::FAST_LANE_QUEUE ? SendCore::FAST_LANE_WAIT_MS : 0);

        if ($wait !== null) {
            $this->release($wait);
        }
    }

    public function failed(?\Throwable $e): void
    {
        if ($deferred = DeferredSend::find($this->deferredId)) {
            app(SendCore::class)->expireDeferred($deferred);
        }
    }
}
