<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\SecurityEvent;
use App\Models\SendLog;
use App\Models\User;
use App\Services\AccountHealth;
use App\Services\AppealService;
use App\Services\PolicyAcceptances;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Trust & Safety appeal queue: every appeal with the account it belongs
 * to, the evidence needed to decide it, and the decision actions.
 */
class AppealController extends Controller
{
    public function __construct(protected AppealService $appeals) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in([...Appeal::STATUSES, 'open', 'all'])],
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'min:5', 'max:100'],
        ]);

        $status = $data['status'] ?? 'open';
        $q = trim((string) ($data['q'] ?? ''));

        $query = Appeal::query()
            ->with(['user:id,name,email,plan,is_paused,suspended_at,created_at', 'restriction', 'decider:id,email'])
            ->when($status === 'open', fn ($b) => $b->whereIn('status', Appeal::OPEN))
            ->when(! in_array($status, ['open', 'all'], true), fn ($b) => $b->where('status', $status))
            ->when($q !== '', function ($b) use ($q) {
                $b->where(function ($w) use ($q) {
                    $w->where('reference', 'like', '%'.strtoupper($q).'%')
                        ->orWhereHas('user', fn ($u) => $u->where('email', 'like', '%'.mb_strtolower($q).'%'));
                    if (ctype_digit($q)) {
                        $w->orWhere('user_id', (int) $q);
                    }
                });
            })
            // Oldest open first - the queue is first in, first out.
            ->orderByRaw("case when status in ('pending','needs_info') then 0 else 1 end")
            ->orderBy($status === 'open' ? 'created_at' : 'id', $status === 'open' ? 'asc' : 'desc');

        $page = $query->paginate($data['per_page'] ?? 25);

        $counts = Appeal::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return response()->json([
            'data' => collect($page->items())->map(fn (Appeal $a) => $this->row($a)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => collect(Appeal::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])
                ->put('open', (int) (($counts[Appeal::PENDING] ?? 0) + ($counts[Appeal::NEEDS_INFO] ?? 0))),
        ]);
    }

    /** Pending count for the nav badge. */
    public function pendingCount(): JsonResponse
    {
        return response()->json(['data' => ['open' => Appeal::whereIn('status', Appeal::OPEN)->count()]]);
    }

    public function show(Appeal $appeal, AccountHealth $health, PolicyAcceptances $acceptances): JsonResponse
    {
        $appeal->load(['restriction', 'messages.author:id,name,email', 'submitter:id,name,email', 'decider:id,email']);
        $user = User::findOrFail($appeal->user_id);

        return response()->json(['data' => [
            'appeal' => $appeal->present(true, true),
            'account' => $this->account($user),
            'health_now' => $health->report($user),
            'restrictions' => AccountRestriction::where('user_id', $user->id)->latest('id')->limit(30)->get()->map->presentOperator(),
            'previous_appeals' => Appeal::where('user_id', $user->id)->whereKeyNot($appeal->id)->latest('id')->limit(30)->get()
                ->map(fn (Appeal $a) => [
                    'id' => $a->id, 'reference' => $a->reference, 'status' => $a->status,
                    'created_at' => $a->created_at?->toIso8601String(), 'decided_at' => $a->decided_at?->toIso8601String(),
                    'decision_reason' => $a->decision_reason,
                ]),
            'policy_acceptances' => $acceptances->history($user, 50)->map->present(),
            'abuse_events' => SecurityEvent::where('user_id', $user->id)->where('event', 'like', 'abuse.%')
                ->latest('id')->limit(20)->get()->map(fn (SecurityEvent $e) => [
                    'event' => $e->event, 'meta' => $e->meta, 'created_at' => $e->created_at?->toIso8601String(),
                ]),
            'problem_recipient_domains' => $this->problemDomains($user),
        ]]);
    }

    public function requestInfo(Request $request, Appeal $appeal): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'min:2', 'max:5000']]);
        $this->appeals->reply($appeal, $request->user(), $data['message'], true);

        return response()->json(['data' => $this->row($appeal->fresh(['user', 'restriction', 'decider']))]);
    }

    public function approve(Request $request, Appeal $appeal): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
            'probation' => ['sometimes', 'nullable', 'array'],
            'probation.daily_limit' => ['required_with:probation', 'integer', 'min:1', 'max:1000000'],
            'probation.days' => ['required_with:probation', 'integer', 'min:1', 'max:90'],
        ]);

        $this->appeals->approve($appeal, $request->user(), $data['reason'] ?? null, $data['probation'] ?? null);

        return response()->json(['data' => $this->row($appeal->fresh(['user', 'restriction', 'decider']))]);
    }

    public function reject(Request $request, Appeal $appeal): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $this->appeals->reject($appeal, $request->user(), $data['reason']);

        return response()->json(['data' => $this->row($appeal->fresh(['user', 'restriction', 'decider']))]);
    }

    protected function row(Appeal $a): array
    {
        return [
            'id' => $a->id,
            'reference' => $a->reference,
            'status' => $a->status,
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
            'decided_at' => $a->decided_at?->toIso8601String(),
            'decided_by' => $a->decider?->email,
            'cause_excerpt' => mb_substr((string) $a->cause, 0, 160),
            'account' => $a->user ? [
                'id' => $a->user->id,
                'name' => $a->user->name,
                'email' => $a->user->email,
                'plan' => $a->user->plan,
                'is_paused' => (bool) $a->user->is_paused,
                'suspended' => $a->user->suspended_at !== null,
            ] : null,
            'restriction' => $a->restriction ? [
                'id' => $a->restriction->id,
                'type' => $a->restriction->type,
                'source' => $a->restriction->source,
                'reason' => $a->restriction->reason,
                'open' => $a->restriction->isOpen(),
                'started_at' => $a->restriction->started_at?->toIso8601String(),
            ] : null,
        ];
    }

    protected function account(User $user): array
    {
        return [
            'id' => $user->id,
            'reference' => 'ACC-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
            'name' => $user->name,
            'email' => $user->email,
            'plan' => $user->plan,
            'created_at' => $user->created_at?->toIso8601String(),
            'signup_ip' => $user->signup_ip,
            'signup_country' => $user->signup_country,
            'is_paused' => (bool) $user->is_paused,
            'paused_reason' => $user->paused_reason,
            'paused_source' => $user->paused_source,
            'suspended_at' => $user->suspended_at?->toIso8601String(),
            'suspended_reason' => $user->suspended_reason,
            'daily_limit' => $user->effectiveDailyLimit(),
            'monthly_limit' => $user->effectiveMonthlyLimit(),
            'probation' => $user->onProbation() ? ['daily_limit' => $user->probation_daily_limit, 'until' => $user->probation_until?->toIso8601String()] : null,
            'domains' => $user->domains()->get(['id', 'domain', 'verification_status', 'sending_enabled', 'created_at'])
                ->map(fn ($d) => [
                    'id' => $d->id, 'domain' => $d->domain, 'status' => $d->verification_status,
                    'sending_enabled' => (bool) $d->sending_enabled, 'created_at' => $d->created_at?->toIso8601String(),
                ]),
            'sent_30d' => SendLog::where('user_id', $user->id)->notSandbox()->sent()->where('created_at', '>=', now()->subDays(30))->count(),
        ];
    }

    /** Which recipient domains the bounces and complaints of the last 30 days came from. */
    protected function problemDomains(User $user): array
    {
        $rows = SendLog::where('user_id', $user->id)->notSandbox()
            ->where('created_at', '>=', now()->subDays(30))
            ->where(fn ($q) => $q->where('status', 'complained')->orWhere(fn ($b) => $b->hardBounced()))
            ->latest('id')->limit(5000)->get(['to_address', 'status']);

        $out = [];
        foreach ($rows as $r) {
            $domain = mb_strtolower(substr(strrchr((string) $r->to_address, '@') ?: '@unknown', 1));
            $out[$domain] ??= ['domain' => $domain, 'bounces' => 0, 'complaints' => 0];
            $out[$domain][$r->status === 'complained' ? 'complaints' : 'bounces']++;
        }

        usort($out, fn ($a, $b) => ($b['bounces'] + $b['complaints']) <=> ($a['bounces'] + $a['complaints']));

        return array_slice($out, 0, 10);
    }
}
