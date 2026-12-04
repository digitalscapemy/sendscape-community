<?php

namespace App\Http\Controllers;

use App\Models\AutomationRun;
use App\Services\AutomationEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AutomationRunController extends Controller
{
    public function show(Request $request, AutomationRun $run): JsonResponse
    {
        abort_unless($run->user_id === $request->account()->id, 404);

        return response()->json(['data' => $run->load(['contact', 'steps', 'version'])->present(withSteps: true)]);
    }

    public function cancel(Request $request, AutomationEngine $engine, AutomationRun $run): JsonResponse
    {
        abort_unless($run->user_id === $request->account()->id, 404);
        abort_unless($run->isActive(), 409, 'This run has already finished.');

        $engine->cancel($run);

        return response()->json(['data' => $run->fresh(['contact', 'steps', 'version'])->present(withSteps: true)]);
    }
}
