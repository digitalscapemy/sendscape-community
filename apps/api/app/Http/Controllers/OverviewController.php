<?php

namespace App\Http\Controllers;

use App\Services\AccountStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The health cockpit feed: quota usage + reputation gauges for the Overview.
 * The numbers are AccountStats::overview(), shared with the MCP server.
 */
class OverviewController extends Controller
{
    public function index(Request $request, AccountStats $stats): JsonResponse
    {
        return response()->json(['data' => $stats->overview($request->account())]);
    }
}
