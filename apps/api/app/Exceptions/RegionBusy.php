<?php

namespace App\Exceptions;

use App\Services\RegionThrottle;
use RuntimeException;

/**
 * The region is at its SES limit right now. Never a refusal: thrown only to
 * a caller that asked to yield (SendBroadcastChunk), which leaves the
 * recipient pending and comes back after retryAfter seconds. Nothing is
 * logged for it.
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
