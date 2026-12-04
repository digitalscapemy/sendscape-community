<?php

namespace App\Exceptions;

/**
 * A payout request that failed a business rule (below the minimum, nothing
 * cleared yet, a request already open, ...). Thrown inside the request
 * transaction so the rollback is automatic; the controller turns the message
 * into a 422. Twin of VoucherRejected.
 */
class PayoutRejected extends \RuntimeException {}
