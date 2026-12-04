<?php

namespace App\Http\Controllers;

use App\Models\AccountRestriction;
use App\Services\AccountHealth;
use App\Services\PolicyAcceptances;
use App\Services\SelfResume;
use App\Services\SuspendedDomainRelease;
use App\Support\Policies;
use App\Support\SendingThresholds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's Health page: every metric that can pause the account, the
 * restriction history, and the record of what they agreed to. Reachable in
 * limited mode while suspended.
 */
class HealthController extends Controller
{
    public function show(Request $request, AccountHealth $health, SelfResume $selfResume): JsonResponse
    {
        $account = $request->account();

        return response()->json(['data' => $health->report($account) + [
            'self_resume' => $selfResume->eligibility($account),
            // Suspended: when the sending domains leave SES (and must be set
            // up again if the suspension is lifted). Null otherwise.
            'domain_release' => SuspendedDomainRelease::status($account),
        ]]);
    }

    /**
     * Resume sending after a mild automatic pause, once per cooldown
     * (SelfResume). The customer confirms they cleaned their list.
     */
    public function selfResume(Request $request, SelfResume $selfResume): JsonResponse
    {
        $request->validate(['confirm' => ['accepted']]);

        $account = $request->account();
        $check = $selfResume->eligibility($account);
        if (! $check['eligible']) {
            return response()->json([
                'error' => 'self_resume_unavailable',
                'reason' => $check['reason'],
                'message' => match ($check['reason']) {
                    'not_paused' => 'Sending is not paused.',
                    'used_recently' => 'You already resumed sending yourself in the last '.SelfResume::COOLDOWN_DAYS.' days. Submit an appeal instead.',
                    default => 'This pause needs a review by our Trust & Safety team. Submit an appeal instead.',
                },
            ], 422);
        }

        $selfResume->resume($account, $request->user());

        return response()->json(['data' => ['resumed' => true]]);
    }

    public function restrictions(Request $request): JsonResponse
    {
        $rows = AccountRestriction::where('user_id', $request->account()->id)
            ->with(['appeals' => fn ($q) => $q->latest('id')])
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AccountRestriction $r) => $r->presentPublic() + [
                'appeals' => $r->appeals->map(fn ($a) => [
                    'id' => $a->id,
                    'reference' => $a->reference,
                    'status' => $a->status,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])->all(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function acceptances(Request $request, PolicyAcceptances $acceptances): JsonResponse
    {
        return response()->json([
            'data' => $acceptances->history($request->account())->map->present(),
            'policies' => Policies::present(),
        ]);
    }

    /** Public: the policies in force and the live thresholds, for the policy pages. */
    public function publicPolicies(): JsonResponse
    {
        return response()->json([
            'policies' => Policies::present(),
            'thresholds' => SendingThresholds::all(),
            'appeals' => [
                'cooldown_days' => (int) config('policies.appeals.cooldown_days'),
                'max_per_restriction' => (int) config('policies.appeals.max_per_restriction'),
                'target_response_business_days' => (int) config('policies.appeals.target_response_business_days'),
            ],
        ]);
    }
}
