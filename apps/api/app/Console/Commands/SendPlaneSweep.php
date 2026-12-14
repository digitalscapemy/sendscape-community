<?php

namespace App\Console\Commands;

use App\Models\SendLog;
use App\Services\SendCore;
use App\Services\SendPlane;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Broadcast messages handed to the send plane that never got a result:
 * failed as `stuck` (never resent - at-most-once), so their broadcast can
 * finish. Only for a region whose send AND results queues are empty: while
 * anything is still waiting there, a "stuck" message may yet be sent or its
 * result applied, and failing it now would be a lie.
 */
class SendPlaneSweep extends Command
{
    protected $signature = 'sendplane:sweep {--dry-run}';

    protected $description = 'Fail send plane messages with no result after sendplane.stuck_minutes';

    public function handle(SendPlane $plane, SendCore $core): int
    {
        $cutoff = now()->subMinutes(max(5, (int) config('sendplane.stuck_minutes', 30)));
        $swept = 0;

        foreach (array_keys((array) config('sendplane.stacks')) as $region) {
            if (! $plane->configured($region)) {
                continue;
            }

            $stuck = SendLog::query()
                ->where('channel', 'broadcast')
                ->where('status', 'queued')
                ->where('created_at', '<', $cutoff)
                ->whereHas('domain', fn ($q) => $q->where('region', $region))
                ->limit(5000)
                ->pluck('id');
            if ($stuck->isEmpty()) {
                continue;
            }

            $status = $plane->status($region);
            $busy = collect(['send', 'results'])->contains(function ($q) use ($status) {
                $queue = $status['queues'][$q] ?? null;

                return $queue === null || $queue['waiting'] + $queue['in_flight'] > 0;
            });
            if ($busy) {
                $this->warn("{$region}: {$stuck->count()} stuck message(s), queues still busy - not swept.");
                Log::warning('Send plane: messages without a result while the queues are busy', ['region' => $region, 'count' => $stuck->count()]);

                continue;
            }

            if ($this->option('dry-run')) {
                $this->line("{$region}: would fail {$stuck->count()} message(s).");

                continue;
            }

            foreach ($stuck as $id) {
                if ($core->applyPlaneResult(['send_log_id' => $id, 'status' => 'failed', 'error_code' => 'stuck']) !== null) {
                    $swept++;
                }
            }
            Log::warning('Send plane: stuck messages failed', ['region' => $region, 'count' => $swept]);
        }

        $this->info("sendplane:sweep: {$swept} message(s) failed as stuck.");

        return self::SUCCESS;
    }
}
