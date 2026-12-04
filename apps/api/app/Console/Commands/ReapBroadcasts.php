<?php

namespace App\Console\Commands;

use App\Mail\BroadcastFinished;
use App\Models\Broadcast;
use App\Services\PlatformMailer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * A broadcast in `sending` only moves when a queue worker runs
 * SendBroadcastChunk. If the worker dies (or was never deployed), the row sits
 * in `sending` forever with no job to call failed(). This sweep is the
 * backstop: no recipient progress for N minutes means nobody is working on
 * it, so mark it failed the same way the chunk job would have.
 */
class ReapBroadcasts extends Command
{
    protected $signature = 'broadcasts:reap {--minutes=30 : Minutes without recipient progress before a broadcast counts as stalled}';

    protected $description = 'Fail broadcasts stuck in `sending` with no worker progress';

    public function handle(PlatformMailer $mailer): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes);

        // updated_at on the broadcast covers the just-dispatched case (no
        // recipients snapshotted yet); the recipient check covers a long
        // fan-out that is still moving.
        $stalled = Broadcast::where('status', 'sending')
            ->where('updated_at', '<', $cutoff)
            ->whereDoesntHave('recipients', fn ($q) => $q->where('updated_at', '>=', $cutoff))
            ->get();

        foreach ($stalled as $broadcast) {
            $broadcast->recipients()->where('status', 'pending')->update([
                'status' => 'skipped',
                'error' => 'stalled',
            ]);

            $sent = $broadcast->recipients()->where('status', 'sent')->count();

            $broadcast->forceFill([
                'status' => 'failed',
                'sent_count' => $sent,
                'failed_count' => $broadcast->recipients()->where('status', 'failed')->count(),
                'skipped_count' => $broadcast->recipients()->where('status', 'skipped')->count(),
                'error' => "Sending stalled: no progress for {$minutes} minutes. Contact support if this repeats.",
                'sent_at' => now(),
            ])->save();

            // Operators need to know: a stalled broadcast means the worker is
            // down, and the worker also carries billing and security mail.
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

        $this->info("broadcasts:reap: {$stalled->count()} stalled broadcast(s) failed.");

        return self::SUCCESS;
    }
}
