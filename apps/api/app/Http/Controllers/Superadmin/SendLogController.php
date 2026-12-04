<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Models\SendLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The global send log across all users - the fastest way to spot an abusive
 * sender before the shared SES account takes the hit.
 */
class SendLogController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => 'sometimes|date_format:Y-m-d',
            'to' => 'sometimes|date_format:Y-m-d',
        ]);

        $logs = SendLog::with('user:id,name,email')
            ->when($request->filled('status'), fn ($q) => $q->statusFilter((string) $request->string('status')))
            ->when($request->filled('search'), fn ($q) => $q->where('to_address', 'like', '%'.$request->string('search').'%'))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('domain_id'), fn ($q) => $q->where('domain_id', $request->integer('domain_id')))
            ->when($request->filled('region'), fn ($q) => $q->inRegion((string) $request->string('region')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', Carbon::parse($request->string('from'))->startOfDay()))
            // Half-open end, same convention as the customer send log.
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', Carbon::parse($request->string('to'))->addDay()->startOfDay()))
            ->latest()
            ->paginate($this->perPage($request, 50));

        return response()->json($logs);
    }
}
