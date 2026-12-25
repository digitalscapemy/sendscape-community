<?php

namespace App\Exceptions;

use App\Services\RegionThrottle;
use RuntimeException;

/**
 * The region is at its SES limit right now. Never a refusal. Leaves SendCore
 * only for a caller that asked to yield (SendBroadcastChunk), which keeps the
 * recipient pending and comes back after retryAfter seconds; inside SendCore
 * it also carries SES's own "daily quota used up" from deliver() to the
 * caller, which parks the message. No send log row is written for it.
 */
class RegionBusy extends RuntimeException
{
    public function __construct(public readonly string $region, public readonly string $verdict)
    {
        parent::__construct("Region {$region} is at its {$verdict} limit.");
    }

    public function retryAfter(): int
    {
        return RegionThrottle::retryAfter($this->verdict);
    }
}
