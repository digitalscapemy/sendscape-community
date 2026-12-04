<?php

namespace App\Console\Commands;

use App\Contracts\QuotaPolicy;
use App\Models\IdempotencyKey;
use App\Models\InboundEmail;
use App\Models\SendLog;
use App\Models\SendLogEvent;
use App\Models\User;
use App\Services\InboundStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Retention sweep (03:20 MYT, after security:prune).
 *
 * send_logs follow the retention windows the QuotaPolicy gives
 * (config/quota.php self-hosted; each user's CURRENT plan in Cloud). A two-day grace sits on top of
 * the documented number so the 07:00 usage digest, which closes an anchored
 * billing month of up to 31 days, never loses day one of the period.
 * broadcast_recipients.send_log_id is nullOnDelete, so pruning under a
 * broadcast is safe.
 *
 * Chunked deletes, like security:prune: one unbounded DELETE would lock the
 * table on a busy night.
 */
class PruneLogs extends Command
{
    public const GRACE_DAYS = 2;

    protected $signature = 'logs:prune {--webhook-days=30 : Retention for webhook delivery attempts}';

    protected $description = 'Delete send logs past their retention window, expired idempotency keys and old webhook deliveries';

    public function handle(QuotaPolicy $quota): int
    {
        // Retention groups come from the QuotaPolicy (one window on a
        // self-hosted install, one per plan in Cloud). Null means the source
        // could not be read, and guessing could delete history someone is
        // owed - refuse.
        $groups = $quota->logRetention();

        if ($groups === null) {
            Log::error('logs:prune: retention windows unavailable - nothing pruned');
            $this->error('logs:prune: retention windows unavailable (plan catalog empty or missing the free plan?) - refusing to prune.');

            return self::FAILURE;
        }

        $logs = 0;
        $events = 0;
        $received = 0;

        // One query per group, not one per user. The timeline rows
        // (send_log_events) follow the same window - they have no FK to the
        // log on purpose, so they are pruned here, not by cascade.
        foreach ($groups as [$scope, $days]) {
            $cutoff = now()->subDays($days + self::GRACE_DAYS);
            $users = User::query()->select('id');
            $scope($users);
            $logs += $this->chunkedDelete(SendLog::whereIn('user_id', $users)->where('created_at', '<', $cutoff));
            $events += $this->chunkedDelete(SendLogEvent::whereIn('user_id', $users)->where('created_at', '<', $cutoff));
            $received += $this->pruneInbound(InboundEmail::whereIn('user_id', $users)->where('received_at', '<', $cutoff));
        }

        $keys = $this->chunkedDelete(IdempotencyKey::where('expires_at', '<', now()));

        $deliveries = 0;
        if (Schema::hasTable('webhook_deliveries')) {
            $days = max(1, (int) $this->option('webhook-days'));
            $deliveries = $this->chunkedDelete(DB::table('webhook_deliveries')->where('created_at', '<', now()->subDays($days)));
        }

        $this->info("logs:prune: {$logs} send logs, {$events} timeline events, {$received} received emails, {$keys} idempotency keys, {$deliveries} webhook deliveries removed.");

        return self::SUCCESS;
    }

    /**
     * Received mail follows the same window as the send log, and takes its
     * stored objects (R2 or the S3 landing bucket) with it - unless another
     * row (the same message to a second domain, maybe on another plan) still
     * points at them. A storage failure never stops the sweep.
     */
    protected function pruneInbound($query): int
    {
        $deleted = 0;

        do {
            $rows = (clone $query)->orderBy('id')->limit(1000)->get(['id', 'storage', 'storage_key']);

            if ($rows->isEmpty()) {
                break;
            }

            InboundEmail::whereIn('id', $rows->pluck('id'))->delete();
            $deleted += $rows->count();

            foreach ($rows->whereNotNull('storage_key')->unique('storage_key') as $row) {
                app(InboundStorage::class)->forget($row->storage, $row->storage_key);
            }
        } while (true);

        return $deleted;
    }

    protected function chunkedDelete($query): int
    {
        $deleted = 0;

        do {
            $batch = (clone $query)->limit(1000)->delete();
            $deleted += $batch;
        } while ($batch > 0);

        return $deleted;
    }
}
