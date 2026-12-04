<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Platform-wide pause for the automation engine (superadmin > Integrations,
 * or `php artisan automations:pause`). Lets a deploy ship the engine dark
 * and lets an operator stop every automation at once without touching any
 * customer's configuration.
 *
 * While paused:
 *   - events are still LOGGED (contact_events), so nothing a customer sends
 *     is lost from the event log - but they enrol and resume nothing;
 *   - advance() leaves running runs exactly where they are;
 *   - wake() does not move parked runs, so delays simply run long.
 * Resuming redispatches every running run at once (see AutomationEngine::reap).
 *
 * Read on every event, so the value is cached briefly; set() clears it.
 */
class AutomationSwitch
{
    public const KEY = 'automations.paused';

    protected const CACHE_KEY = 'automations:paused';

    public function paused(): bool
    {
        return Cache::remember(self::CACHE_KEY, 30, fn () => Setting::get(self::KEY) === '1');
    }

    public function set(bool $paused): void
    {
        // Unpaused deletes the row: "unset" and "running" are the same state.
        Setting::set(self::KEY, $paused ? '1' : null);
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array{paused: bool} */
    public function status(): array
    {
        return ['paused' => $this->paused()];
    }
}
