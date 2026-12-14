<?php

namespace App\Console\Commands;

use App\Services\SendPlane;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Size each active cell's Lambda pool to its region's bulk rate
 * (Superadmin > Regions max_send_rate). Also runs every five minutes, so a
 * stack redeploy that resets MaximumConcurrency to the template default,
 * or an AWS account limit increase, is picked up without anyone acting.
 */
class SendPlaneSync extends Command
{
    protected $signature = 'sendplane:sync {--region=} {--all : Also regions not switched to the plane}';

    protected $description = 'Sync the send plane Lambda concurrency to the region send rate';

    public function handle(SendPlane $plane): int
    {
        $regions = $this->option('region') ? [(string) $this->option('region')] : array_keys((array) config('sendplane.stacks'));

        foreach ($regions as $region) {
            if (! $plane->configured($region) || (! $plane->active($region) && ! $this->option('all') && ! $this->option('region'))) {
                continue;
            }
            try {
                $r = $plane->syncConcurrency($region);
                $this->line(sprintf('%s: concurrency %s -> %d (account limit %s)%s', $region, $r['from'] ?? '-', $r['to'], $r['account_limit'] ?? '?', $r['changed'] ? '' : ' unchanged'));
                if ($r['changed']) {
                    Log::info('Send plane concurrency synced', ['region' => $region] + $r);
                }
            } catch (\Throwable $e) {
                $this->error("{$region}: {$e->getMessage()}");
                Log::warning('Send plane: concurrency sync failed', ['region' => $region, 'error' => $e->getMessage()]);
            }
        }

        return self::SUCCESS;
    }
}
