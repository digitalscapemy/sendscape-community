<?php

namespace App\Console\Commands;

use App\Jobs\PrepareBroadcast;
use App\Mail\BroadcastFinished;
use App\Models\Broadcast;
use App\Services\PlatformMailer;
use App\Services\SendCore;
use App\Support\BroadcastPreflight;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Starts every `scheduled` broadcast whose time has come. Runs every minute
 * under withoutOverlapping(); each row is claimed inside its own transaction
 * with a row lock and a status re-check, so two overlapping ticks (or a tick
 * racing a dashboard cancel) can never start one broadcast twice. NOTE:
 * lockForUpdate is a no-op on SQLite, so the test suite pins the re-check;
 * the real guarantee in production is the Postgres row lock plus the mutex.
 *
 * The send-click rails run AGAIN here (BroadcastPreflight) - a domain can be
 * disabled, an account paused or a segment broken between scheduling and
 * firing. A refusal becomes a `failed` row with the customer-readable reason
 * plus the same "finished" notification the fan-out sends, never a stuck
 * `scheduled` row and never an exception that stops the loop.
 */
class DispatchScheduledBroadcasts extends Command
{
    protected $signature = 'broadcasts:dispatch-scheduled {--limit=200 : Broadcasts to start per run}';

    protected $description = 'Start every scheduled broadcast whose time has come';

    public function handle(SendCore $core, PlatformMailer $mailer): int
    {
        $ids = Broadcast::where('status', 'scheduled')
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        $started = 0;
        $failed = 0;

        foreach ($ids as $id) {
            [$outcome, $broadcast, $reason] = DB::transaction(function () use ($id, $core) {
                $broadcast = Broadcast::whereKey($id)->lockForUpdate()->first();
                if (! $broadcast || $broadcast->status !== 'scheduled' || ! $broadcast->scheduled_at || $broadcast->scheduled_at->isFuture()) {
                    return ['skipped', $broadcast, null];
                }

                $user = $broadcast->user;
                $pre = $user ? BroadcastPreflight::run($user, $broadcast, $core) : null;
                if (! $pre || ! $pre->ok) {
                    $reason = $pre?->message ?? 'The account that owns this broadcast no longer exists.';
                    $broadcast->forceFill(['status' => 'failed', 'error' => $reason, 'sent_at' => now()])->save();

                    return ['failed', $broadcast, $reason];
                }

                $broadcast->forceFill(['status' => 'sending', 'domain_id' => $pre->domain->id, 'error' => null, 'started_at' => now()])->save();

                return ['started', $broadcast, null];
            });

            // Side effects only after the claim has committed.
            if ($outcome === 'started') {
                PrepareBroadcast::dispatch($broadcast->id);
                $started++;
                $this->line("✓ #{$broadcast->id} started");
            } elseif ($outcome === 'failed') {
                $failed++;
                $this->line("! #{$broadcast->id} failed: {$reason}");
                Log::info('broadcasts:dispatch-scheduled: scheduled broadcast refused at send time', [
                    'broadcast' => $broadcast->id, 'user' => $broadcast->user_id, 'reason' => $reason,
                ]);
                if ($broadcast->user) {
                    $mailer->send($broadcast->user, 'broadcast.finished', new BroadcastFinished($broadcast, 0, 0), 'broadcast:'.$broadcast->id);
                }
            }
        }

        $this->info("broadcasts:dispatch-scheduled: {$started} started, {$failed} failed.");

        return self::SUCCESS;
    }
}
