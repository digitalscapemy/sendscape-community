<?php

namespace App\Console\Commands;

use App\Services\SendCore;
use App\Services\SendPlane;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Apply the Lambda sender's results (accepted + message id, or failed) to
 * their `queued` send logs. Runs from the scheduler every minute for up to
 * --max-time seconds (no extra EasyPanel service); several --slot values
 * run side by side when one is not enough. A result is deleted from SQS
 * only once applied; applying is idempotent, so a crash mid-batch only
 * means the same results are seen again.
 */
class SendPlaneResults extends Command
{
    protected $signature = 'sendplane:results
        {--region= : One region (default: every region with a cell)}
        {--max-time=55 : Seconds to keep polling}
        {--slot=1 : Parallel instance number (only names the mutex)}';

    protected $description = 'Apply send plane results to queued send logs';

    public function handle(SendPlane $plane, SendCore $core): int
    {
        $regions = $this->option('region') ? [(string) $this->option('region')] : array_keys((array) config('sendplane.stacks'));
        $regions = array_values(array_filter($regions, fn ($r) => $plane->configured($r)));
        if ($regions === []) {
            return self::SUCCESS;
        }

        $until = microtime(true) + max(1, (int) $this->option('max-time'));
        $applied = 0;

        while (microtime(true) < $until) {
            $idle = true;
            foreach ($regions as $region) {
                // Short polls when several regions share one loop.
                $messages = $plane->receive($region, 'results', 10, count($regions) > 1 ? 1 : (int) min(20, max(1, $until - microtime(true))));
                if ($messages === []) {
                    continue;
                }
                $idle = false;

                $done = [];
                foreach ($messages as $m) {
                    $result = json_decode($m['body'], true);
                    if (! is_array($result) || ! isset($result['send_log_id'])) {
                        Log::warning('Send plane: unreadable result dropped', ['region' => $region, 'body' => mb_substr($m['body'], 0, 200)]);
                        $done[] = $m['receipt'];

                        continue;
                    }
                    try {
                        if ($core->applyPlaneResult($result) !== null) {
                            $applied++;
                        }
                        $done[] = $m['receipt'];
                    } catch (\Throwable $e) {
                        // Left in the queue: it comes back after the visibility timeout.
                        Log::error('Send plane: result not applied', ['region' => $region, 'send_log' => $result['send_log_id'], 'error' => $e->getMessage()]);
                    }
                }
                if ($done !== []) {
                    $plane->delete($region, 'results', $done);
                }
            }
            if ($idle && count($regions) > 1) {
                usleep(500_000);
            }
        }

        if ($applied > 0) {
            $this->info("sendplane:results: {$applied} result(s) applied.");
        }

        return self::SUCCESS;
    }
}
