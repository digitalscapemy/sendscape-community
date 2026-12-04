<?php

namespace App\Contracts;

use App\Models\User;

/**
 * Per-account pacing on top of the quota and the region throttle, counted in
 * recipients. Mail over the pace is parked as `queued` like any other paced
 * send and retried later.
 *
 * Core binds no pacing; Cloud slows brand-new free accounts.
 */
interface SendPacing
{
    /** The verdict a parked send carries; see RegionThrottle::retryAfter(). */
    public const HOURLY = 'hourly';

    /** Reserve $units now. False = over the pace, nothing reserved. */
    public function attempt(User $user, int $units): bool;

    /** Hand units back when the send did not happen after all. */
    public function release(User $user, int $units): void;
}
