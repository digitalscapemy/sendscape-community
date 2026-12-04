<?php

namespace App\Console\Commands;

use App\Services\AutomationEngine;
use Illuminate\Console\Command;

/**
 * Every minute: resume automation runs whose delay is over, send runs whose
 * wait_for_event timed out down their `timeout` branch, and redispatch runs
 * that are `running` but lost their job. Does nothing while the engine is
 * paused (AutomationSwitch).
 */
class WakeAutomationRuns extends Command
{
    protected $signature = 'automations:wake {--limit=500 : Runs per batch} {--budget=50 : Seconds to keep taking batches}';

    protected $description = 'Resume automation runs whose delay or wait timeout has passed, and recover stuck runs';

    public function handle(AutomationEngine $engine): int
    {
        $woken = $engine->wake((int) $this->option('limit'), (int) $this->option('budget'));
        $reaped = $engine->reap();
        $this->info("Woke {$woken} run(s), redispatched {$reaped} stuck run(s).");

        return self::SUCCESS;
    }
}
