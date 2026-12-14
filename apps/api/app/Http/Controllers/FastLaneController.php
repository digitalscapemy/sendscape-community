<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Models\FastLaneRequest;
use App\Services\FastLane;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The customer side of per-domain fast lane (App\Services\FastLane): see the
 * state and what stands in the way, send a request with evidence, withdraw a
 * pending one. Approval is an operator's.
 */
class FastLaneController extends Controller
{
    public function __construct(protected FastLane $fastLane) {}

    public function show(Request $request, Domain $domain): JsonResponse
    {
        $this->own($request, $domain);

        return response()->json(['data' => $this->state($request, $domain)]);
    }

    public function store(Request $request, Domain $domain): JsonResponse
    {
        $this->own($request, $domain);

        $data = $request->validate([
            'use_case' => ['required', Rule::in(FastLaneRequest::USE_CASES)],
            'use_case_detail' => ['required', 'string', 'min:20', 'max:2000'],
            'daily_volume' => ['required', 'integer', 'min:1', 'max:10000000'],
            'peak_per_hour' => ['required', 'integer', 'min:1', 'max:1000000'],
            'list_source' => ['required', 'string', 'min:10', 'max:2000'],
            'unsubscribe' => ['required', 'string', 'min:5', 'max:1000'],
            'website_url' => ['required', 'url:https,http', 'max:500'],
            'sample_subject' => ['required', 'string', 'max:255'],
            'sample_body' => ['required', 'string', 'max:20000'],
        ]);

        if ($blockers = $this->fastLane->blockers($request->account(), $domain)) {
            return response()->json(['error' => 'not_eligible', 'message' => $blockers[0], 'blockers' => $blockers], 422);
        }

        $this->fastLane->submit($request->account(), $domain, $data);

        return response()->json(['data' => $this->state($request, $domain)], 201);
    }

    public function destroy(Request $request, Domain $domain): JsonResponse
    {
        $this->own($request, $domain);

        FastLaneRequest::where('domain_id', $domain->id)->where('status', 'pending')->get()
            ->each(fn (FastLaneRequest $r) => $this->fastLane->withdraw($r));

        return response()->json(['data' => $this->state($request, $domain)]);
    }

    protected function own(Request $request, Domain $domain): void
    {
        abort_unless($domain->user_id === $request->account()->id, 404);
    }

    protected function state(Request $request, Domain $domain): array
    {
        $domain->refresh();
        $latest = FastLaneRequest::where('domain_id', $domain->id)->latest('id')->first();

        return [
            'fast_lane_at' => $domain->fast_lane_at?->toIso8601String(),
            'blockers' => $this->fastLane->blockers($request->account(), $domain),
            'request' => $latest?->present(),
        ];
    }
}
