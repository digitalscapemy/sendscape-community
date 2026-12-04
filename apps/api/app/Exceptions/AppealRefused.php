<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** An appeal action the rules do not allow. Renders as {error, message} 422. */
class AppealRefused extends Exception
{
    public function __construct(public string $code_, string $message)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->code_, 'message' => $this->getMessage()], 422);
    }
}
