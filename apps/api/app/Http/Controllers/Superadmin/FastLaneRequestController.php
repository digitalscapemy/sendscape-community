<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Models\FastLaneRequest;
use App\Services\FastLane;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Superadmin > Trust & Safety > Fast lane: review customers' requests. */
class FastLaneRequestController extends Controller
{
    use PerPage;

    public function __construct(protected FastLane $fastLane) {}

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'pending');

        $rows = FastLaneRequest::query()->with(['user', 'domain', 'reviewer:id,name'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->latest('id')
            ->paginate($this->perPage($request, 25))
            ->through(fn (FastLaneRequest $r) => $r->presentForOperator());

        return response()->json($rows->toArray() + [
            'counts' => ['pending' => FastLaneRequest::where('status', 'pending')->count()],
        ]);
    }

    public function approve(Request $request, FastLaneRequest $fastLaneRequest): JsonResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null;

        abort_unless($this->fastLane->approve($fastLaneRequest, $request->user(), $note), 409, 'This request is no longer pending.');

        return response()->json(['data' => $fastLaneRequest->fresh(['user', 'domain', 'reviewer'])->presentForOperator()]);
    }

    public function reject(Request $request, FastLaneRequest $fastLaneRequest): JsonResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'min:5', 'max:2000']])['note'];

        abort_unless($this->fastLane->reject($fastLaneRequest, $request->user(), $note), 409, 'This request is no longer pending.');

        return response()->json(['data' => $fastLaneRequest->fresh(['user', 'domain', 'reviewer'])->presentForOperator()]);
    }
}
