<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\User;
use App\Services\AccountHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * One account's full restriction history for operators: how many times it
 * was paused, suspended or put under review, and how each one ended
 * (approved appeal, an operator, or on its own), plus every row in order.
 */
class UserRestrictionController extends Controller
{
    public function index(User $user): JsonResponse
    {
        $rows = AccountRestriction::where('user_id', $user->id)
            ->with(['appeals' => fn ($q) => $q->latest('id')])
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->get();

        $operators = User::whereIn('id', $rows->pluck('lifted_by')->filter()->unique())
            ->pluck('name', 'id');

        $appeals = $rows->flatMap->appeals;

        return response()->json([
            'data' => [
                'summary' => [
                    'pause' => $this->tally($rows, AccountRestriction::PAUSE),
                    'suspend' => $this->tally($rows, AccountRestriction::SUSPEND),
                    'review' => $this->tally($rows, AccountRestriction::REVIEW),
                    'appeals' => [
                        'total' => $appeals->count(),
                        'approved' => $appeals->where('status', Appeal::APPROVED)->count(),
                        'rejected' => $appeals->where('status', Appeal::REJECTED)->count(),
                        'withdrawn' => $appeals->where('status', Appeal::WITHDRAWN)->count(),
                        'open' => $appeals->filter(fn (Appeal $a) => $a->isOpen())->count(),
                    ],
                ],
                'items' => $rows->map(fn (AccountRestriction $r) => [
                    'id' => $r->id,
                    'type' => $r->type,
                    'source' => $r->source,
                    'reason' => $r->reason,
                    'started_at' => $r->started_at?->toIso8601String(),
                    'lifted_at' => $r->lifted_at?->toIso8601String(),
                    'lift_reason' => $r->lift_reason,
                    'lifted_via' => $r->liftedVia(),
                    'lifted_by' => $r->lifted_by ? ['id' => $r->lifted_by, 'name' => $operators[$r->lifted_by] ?? null] : null,
                    'duration_seconds' => $r->started_at
                        ? (int) $r->started_at->diffInSeconds($r->lifted_at ?? now(), true)
                        : null,
                    'appeals' => $r->appeals->map(fn (Appeal $a) => [
                        'id' => $a->id,
                        'reference' => $a->reference,
                        'status' => $a->status,
                        'created_at' => $a->created_at?->toIso8601String(),
                        'decided_at' => $a->decided_at?->toIso8601String(),
                    ])->values()->all(),
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * The customer's own Account health report, as the operator sees it:
     * live metrics, signals, volume and the open restriction, plus a daily
     * sent / hard-bounce / complaint history over ?days=7|30|90.
     */
    public function health(Request $request, User $user, AccountHealth $health): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['sometimes', 'integer', Rule::in([7, 30, 90])]])['days'] ?? 30);

        return response()->json([
            'data' => $health->report($user, false) + [
                'series' => $health->series($user, $days),
                'series_days' => $days,
            ],
        ]);
    }

    /** @param  \Illuminate\Support\Collection<int, AccountRestriction>  $rows */
    protected function tally($rows, string $type): array
    {
        $of = $rows->where('type', $type);
        $via = $of->map->liftedVia()->filter()->countBy();

        return [
            'total' => $of->count(),
            'open' => $of->filter->isOpen()->count(),
            'lifted_by_appeal' => $via['appeal'] ?? 0,
            'lifted_by_operator' => $via['operator'] ?? 0,
            'lifted_automatically' => $via['automatic'] ?? 0,
            'escalated' => $via['escalated'] ?? 0,
            'by_source' => $of->countBy('source')->all(),
        ];
    }
}
