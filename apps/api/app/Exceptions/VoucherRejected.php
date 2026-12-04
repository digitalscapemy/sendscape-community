<?php

namespace App\Exceptions;

/**
 * A redeem attempt that failed a business rule (unknown code, expired,
 * exhausted, ...). Thrown inside the redeem transaction so the rollback is
 * automatic; the controller turns the message into a 422.
 */
class VoucherRejected extends \RuntimeException {}
