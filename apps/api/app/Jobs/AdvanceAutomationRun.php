<?php

namespace App\Jobs;

use App\Models\AutomationRun;
use App\Services\AutomationEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Execute one automation run until it parks or ends. Every step writes its
 * own row before the next begins, so a retry resumes at the step that did
 * not finish rather than repeating earlier ones.
 *
 * Own queue, `automations` (deploy/services.md: `automation-worker`). The
 * 2026-11-01 soak showed one customer enrolling 10k contacts holds a single
 * worker for ~16 minutes; on `default` that would have queued every signup
 * TAC, password reset and broadcast chunk behind them.
 */
class AdvanceAutomationRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * Thrown exceptions end the job after this many; a send step claims
     * itself before the provider call (AutomationEngine::advance), so a
     * retry never repeats an email that may already have gone out.
     */
    public int $maxExceptions = 3;

    public int $timeout = 120;

    public const QUEUE = 'automations';

    public function __construct(public int $runId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(AutomationEngine $engine): void
    {
        $engine->advance($this->runId);
    }

    public function failed(?\Throwable $e): void
    {
        AutomationRun::whereKey($this->runId)->where('status', 'running')->update([
            'status' => 'failed',
            'error' => 'The run stopped unexpectedly. Contact support if it keeps happening.',
            'completed_at' => now(),
        ]);
        Log::error('AdvanceAutomationRun failed', ['run' => $this->runId, 'error' => $e?->getMessage()]);
    }
}
