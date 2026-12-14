<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Models\SendLog;
use App\Models\SendStream;
use App\Models\User;
use App\Services\BulkGate;
use App\Services\SendCore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 of the bulk guard, for every account: from send_logs, spot blasts
 * through the transactional doors in the last bulk.window_minutes and open a
 * stream for each - `watch` (alert only) for proven and fast-lane accounts,
 * `staged` for the rest when SendCore did not already catch it. Also closes
 * streams that went quiet.
 */
class WatchBulkSends extends Command
{
    protected $signature = 'sends:bulk-watch';

    protected $description = 'Spot bulk sends through the API, MCP, SMTP and automations; alert and stage them';

    public function handle(BulkGate $gate): int
    {
        $idle = now()->subMinutes((int) config('bulk.idle_minutes', 30));
        $ended = SendStream::whereIn('status', ['watch', 'staged', 'passed', 'released'])
            ->where('last_seen_at', '<', $idle)
            ->update(['status' => 'ended', 'updated_at' => now()]);
        // Held mail expires after SendCore::DEFER_MAX_HOURS; so does the hold.
        SendStream::where('status', 'held')->where('last_seen_at', '<', now()->subHours(SendCore::DEFER_MAX_HOURS))
            ->update(['status' => 'ended', 'updated_at' => now()]);

        if (! config('bulk.enabled', true)) {
            return self::SUCCESS;
        }

        $since = now()->subMinutes((int) config('bulk.window_minutes', 10));
        $recent = fn () => SendLog::where('created_at', '>=', $since)
            ->whereIn('channel', (array) config('bulk.channels', []))
            ->whereNotIn('status', ['rejected']);

        $opened = 0;
        $found = [];

        // Per domain: a fast-lane domain's blast is only watched.
        $fastLane = Domain::whereNotNull('fast_lane_at')->pluck('id')->flip();

        $subjects = $recent()->select('user_id', 'domain_id', 'subject', DB::raw('count(*) as n'))
            ->groupBy('user_id', 'domain_id', 'subject')
            ->having(DB::raw('count(*)'), '>=', (int) config('bulk.subject_threshold', 200))
            ->get();
        foreach ($subjects as $row) {
            $found[] = [(int) $row->user_id, BulkGate::fingerprint($row->subject), $row->subject, (int) $row->n, isset($fastLane[$row->domain_id])];
        }

        // Whole account: only mail from domains without fast lane counts
        // towards staging; with it, the blast is watched.
        $perDomain = $recent()->select('user_id', 'domain_id', DB::raw('count(*) as n'))
            ->groupBy('user_id', 'domain_id')
            ->get()
            ->groupBy('user_id');
        foreach ($perDomain as $userId => $rows) {
            $total = (int) $rows->sum('n');
            if ($total < (int) config('bulk.account_threshold', 1000)) {
                continue;
            }
            $normal = (int) $rows->reject(fn ($r) => isset($fastLane[$r->domain_id]))->sum('n');
            $found[] = [(int) $userId, null, null, $total, $normal < (int) config('bulk.account_threshold', 1000)];
        }

        foreach ($found as [$userId, $fingerprint, $subject, $count, $fastLaneOnly]) {
            $user = User::find($userId);
            if (! $user) {
                continue;
            }

            $existing = SendStream::where('user_id', $userId)->whereIn('status', SendStream::ACTIVE)
                ->where('last_seen_at', '>=', $idle)->get()
                ->first(fn (SendStream $s) => $s->matches($fingerprint));
            if ($existing) {
                if ($existing->status === 'watch') {
                    $existing->forceFill(['last_seen_at' => now(), 'sent' => max($existing->sent, $count)])->save();
                }

                continue;
            }

            if ($gate->open($user, $fingerprint, $subject, $count, $fastLaneOnly || $gate->exempt($user) ? 'watch' : 'staged')) {
                $opened++;
            }
        }

        $this->info("sends:bulk-watch: {$opened} stream(s) opened, {$ended} ended.");

        return self::SUCCESS;
    }
}
