<?php

namespace App\Console\Commands;

use App\Models\SendLog;
use Illuminate\Console\Command;

/**
 * Messages SES accepted that never got a final event (Delivery, Bounce,
 * Complaint) within SendLog::STALE_HOURS. SES itself gives up retrying long
 * before that, so no result is coming: the status stays as it was (it is
 * what we know), and the Reason column says so instead of looking pending
 * forever. A late event still settles the row as usual.
 */
class CloseStaleSends extends Command
{
    protected $signature = 'sends:close-stale';

    protected $description = 'Mark accepted/delayed sends with no final result after 48 hours';

    public function handle(): int
    {
        $closed = 0;

        SendLog::query()
            ->whereIn('status', ['accepted', 'delayed'])
            ->where('created_at', '<', now()->subHours(SendLog::STALE_HOURS))
            ->where(fn ($q) => $q->whereNull('status_reason')->orWhere('status_reason', 'not like', SendLog::STALE_REASON.'%'))
            ->select(['id', 'status_reason'])
            ->chunkById(500, function ($logs) use (&$closed) {
                foreach ($logs as $log) {
                    $reason = SendLog::STALE_REASON.($log->status_reason ? " (last: {$log->status_reason})" : '');
                    SendLog::whereKey($log->id)->update(['status_reason' => mb_substr($reason, 0, 255)]);
                    $closed++;
                }
            });

        if ($closed > 0) {
            $this->info("sends:close-stale: {$closed} send(s) marked.");
        }

        return self::SUCCESS;
    }
}
