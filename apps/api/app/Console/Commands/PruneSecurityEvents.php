<?php

namespace App\Console\Commands;

use App\Models\SecurityEvent;
use Illuminate\Console\Command;

/**
 * Retention for the security ledger.
 *
 * 180 days: long enough to answer "what happened to my account last quarter",
 * short enough to be defensible under PDPA data minimisation - these rows
 * carry IP addresses and user agents.
 */
class PruneSecurityEvents extends Command
{
    protected $signature = 'security:prune {--days=180 : Retention window}';

    protected $description = 'Delete security events older than the retention window';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);

        // Chunked: one unbounded DELETE would lock the table on a busy night.
        $deleted = 0;
        do {
            $batch = SecurityEvent::where('created_at', '<', $cutoff)->limit(1000)->delete();
            $deleted += $batch;
        } while ($batch > 0);

        $this->info("security:prune: {$deleted} events older than {$days} days removed.");

        return self::SUCCESS;
    }
}
