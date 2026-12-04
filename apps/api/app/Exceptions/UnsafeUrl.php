<?php

namespace App\Exceptions;

use RuntimeException;

/** A customer-supplied URL the platform must not fetch. The message is customer-facing. */
class UnsafeUrl extends RuntimeException {}
