<?php

namespace App\Http\Controllers;

use App\Services\AccountStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Per-day send counts by status plus period totals and previous-period totals
 * for the delta badges. Feeds the Overview chart (`range`) and the Email
 * Metrics widgets (`domain_id` + `from`/`to`, the same filters as the list).
 * The maths is AccountStats::sends(), shared with the MCP server.
 */
class StatsController extends Controller
{
    public function sends(Request $request, AccountStats $stats): JsonResponse
    {
        $validated = $request->validate(AccountStats::sendsRules());

        return response()->json(['data' => $stats->sends($request->account(), $validated)]);
    }
}
