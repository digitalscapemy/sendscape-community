<?php

namespace App\Console\Commands;

use App\Services\AutomationEngine;
use App\Services\AutomationSwitch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Operator kill switch for the whole automation engine - the same switch as
 * superadmin > Integrations > Automations, for when the dashboard is the
 * thing that is down. `--resume` lifts it and redispatches every parked run.
 */
class PauseAutomations extends Command
{
    protected $signature = 'automations:pause {--resume : Lift the pause instead}';

    protected $description = 'Pause (or resume) every automation on the platform';

    public function handle(AutomationSwitch $switch, AutomationEngine $engine): int
    {
        $resume = (bool) $this->option('resume');
        $switch->set(! $resume);
        Log::warning($resume ? 'Automations resumed (artisan)' : 'Automations paused (artisan)');

        if ($resume) {
            $count = $engine->reap(0, PHP_INT_MAX);
            $this->info("Automations resumed. Redispatched {$count} run(s); delays due meanwhile wake on the next tick.");
        } else {
            $this->warn('Automations PAUSED platform-wide. Events are still logged; nothing enrols, advances or wakes.');
        }

        return self::SUCCESS;
    }
}
