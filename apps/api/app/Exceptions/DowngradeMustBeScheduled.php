<?php

namespace App\Exceptions;

/**
 * A move to a cheaper plan while the current period is still running. It is
 * never charged now - the customer schedules it for the next renewal
 * (POST /billing/scheduled-change). Controllers turn this into a 422
 * `downgrade_scheduled`.
 */
class DowngradeMustBeScheduled extends \RuntimeException
{
    public function __construct(string $message = 'Moving to a cheaper plan takes effect at your next renewal. Schedule the change instead.')
    {
        parent::__construct($message);
    }
}
