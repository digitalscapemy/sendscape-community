<?php

namespace App\Console\Commands;

use App\Jobs\PrepareBroadcast;
use App\Jobs\SendBroadcastChunk;
use App\Mail\BroadcastFinished;
use App\Models\Broadcast;
use App\Services\PlatformMailer;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A broadcast in `sending` only moves when a queue worker runs its jobs. This
 * sweep finds the ones with no progress for --minutes and RESTARTS them: the
 * worker was down or the server restarted, and the recipients still pending
 * are safe to send (rows already sent are never touched again), so the
 * customer should not have to press anything. SendBroadcastChunk::restart()
 * supersedes any job of the old chain still queued, so this never leaves two
 * chains running.
 *
 * Only a broadcast with no progress for marketing.reap_give_up_hours is
 * failed - the backstop for a worker that never comes back.
 *
 * Restarting before the old job's own retry (DB_QUEUE_RETRY_AFTER) is fine:
 * --minutes is far longer than that, and the restarted chain wins anyway.
 */
class ReapBroadcasts extends Command
{
    protected $signature = 'broadcasts:reap {--minutes=30 : Minutes without progress before a broadcast is restarted}';

    protected $description = 'Restart broadcasts stuck in `sending`; fail ones stuck past the give-up window';

    public function handle(PlatformMailer $mailer): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $giveUpHours = max(1, (int) config('marketing.reap_give_up_hours', 24));

        $restarted = 0;
        $failed = 0;

        foreach ($this->stalled(now()->subMinutes($minutes)) as $broadcast) {
            if ($this->isStalledSince($broadcast, now()->subHours($giveUpHours))) {
                $this->giveUp($broadcast, $giveUpHours, $mailer);
                $failed++;

                continue;
            }

            // At most one restart per window: a restart that makes no
            // progress either (worker still down) is not repeated every ten
            // minutes, it waits for the next window.
            if (! Cache::add("broadcast-reap:{$broadcast->id}", true, $minutes * 60)) {
                continue;
            }

            // No recipients yet = the audience snapshot never finished.
            // PrepareBroadcast is idempotent and starts the chain itself.
            if ($broadcast->recipients()->exists()) {
                SendBroadcastChunk::restart($broadcast->id);
            } else {
                PrepareBroadcast::dispatch($broadcast->id);
            }
            $restarted++;

            // Operators need to know: a stall means the worker was down, and
            // the worker also carries billing and security mail.
            Log::warning('broadcasts:reap: stalled broadcast restarted', [
                'broadcast' => $broadcast->id,
                'user' => $broadcast->user_id,
                'pending' => $broadcast->recipients()->where('status', 'pending')->count(),
            ]);
        }

        $this->info("broadcasts:reap: {$restarted} stalled broadcast(s) restarted, {$failed} failed.");

        return self::SUCCESS;
    }

    /** @return Collection<int, Broadcast> */
    protected function stalled(\DateTimeInterface $cutoff)
    {
        // updated_at on the broadcast covers the just-dispatched case (no
        // recipients snapshotted yet) and the waits that touch() it; the
        // recipient check covers a long fan-out that is still moving.
        return Broadcast::where('status', 'sending')
            ->where('updated_at', '<', $cutoff)
            ->whereDoesntHave('recipients', fn ($q) => $q->where('updated_at', '>=', $cutoff))
            ->get();
    }

    protected function isStalledSince(Broadcast $broadcast, \DateTimeInterface $cutoff): bool
    {
        return $broadcast->updated_at < $cutoff
            && ! $broadcast->recipients()->where('updated_at', '>=', $cutoff)->exists();
    }

    protected function giveUp(Broadcast $broadcast, int $hours, PlatformMailer $mailer): void
    {
        $broadcast->recipients()->where('status', 'pending')->update([
            'status' => 'skipped',
            'error' => 'stalled',
        ]);
        $broadcast->recipients()->where('status', 'sending')->update([
            'status' => 'failed',
            'error' => 'interrupted',
        ]);
        Cache::forget(SendBroadcastChunk::chainKey($broadcast->id));

        $sent = $broadcast->recipients()->where('status', 'sent')->count();

        $broadcast->forceFill([
            'status' => 'failed',
            'sent_count' => $sent,
            'failed_count' => $broadcast->recipients()->where('status', 'failed')->count(),
            'skipped_count' => $broadcast->recipients()->where('status', 'skipped')->count(),
            'error' => "Sending stalled: no progress for {$hours} hours. Contact support if this repeats.",
            'sent_at' => now(),
        ])->save();

        Log::warning('broadcasts:reap: stalled broadcast failed', [
            'broadcast' => $broadcast->id,
            'user' => $broadcast->user_id,
            'sent' => $sent,
        ]);

        if ($broadcast->user) {
            $mailer->send(
                $broadcast->user,
                'broadcast.finished',
                new BroadcastFinished($broadcast, $sent, $broadcast->failed_count),
                'broadcast:'.$broadcast->id,
            );
        }
    }
}
