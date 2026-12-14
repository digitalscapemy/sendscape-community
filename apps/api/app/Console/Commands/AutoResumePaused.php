<?php

namespace App\Console\Commands;

use App\Services\AutoResume;
use Illuminate\Console\Command;

/** Lifts mild reputation pauses that are due (App\Services\AutoResume). */
class AutoResumePaused extends Command
{
    protected $signature = 'reputation:auto-resume';

    protected $description = 'Resume paid accounts 24h after a mild reputation pause with no new complaints';

    public function handle(AutoResume $resume): int
    {
        $n = $resume->run();
        $this->info("{$n} account(s) resumed.");

        return self::SUCCESS;
    }
}
