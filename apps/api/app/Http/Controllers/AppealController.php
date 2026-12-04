<?php

namespace App\Http\Controllers;

use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Services\AppealService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The customer side of appeals. Reachable in limited mode while suspended. */
class AppealController extends Controller
{
    /** The checklist the form offers; stored as the keys the customer ticked. */
    public const REMEDIATION = [
        'removed_bounced' => 'I removed every address that bounced',
        'removed_complainers' => 'I removed everyone who complained or unsubscribed',
        'no_purchased_lists' => 'I do not use purchased, rented or scraped lists',
        'confirmed_opt_in' => 'Every recipient opted in to receive my email',
        'double_opt_in' => 'I added a confirmation step (double opt-in) to sign-up forms',
        'clear_unsubscribe' => 'Every message has a clear unsubscribe link',
        'identified_sender' => 'My sender name, address and content clearly identify my business',
        'fixed_content' => 'I removed the content or links that were flagged',
        'secured_account' => 'I secured my account and API keys (if it was misused)',
    ];

    public function __construct(protected AppealService $appeals) {}

    public function index(Request $request): JsonResponse
    {
        $rows = Appeal::with('restriction', 'submitter:id,name')
            ->where('user_id', $request->account()->id)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map->present();

        return response()->json(['data' => $rows]);
    }

    /** What the form needs: the open restriction, whether an appeal is allowed, the checklist. */
    public function eligibility(Request $request): JsonResponse
    {
        $account = $request->account();
        $restriction = $request->filled('restriction')
            ? AccountRestriction::where('user_id', $account->id)->find((int) $request->input('restriction'))
            // A review is not appealable (sending never stopped), so the
            // default is the open pause or suspension only.
            : AccountRestriction::where('user_id', $account->id)->whereIn('type', AccountRestriction::BLOCKING)
                ->whereNull('lifted_at')->latest('id')->first();

        return response()->json([
            'restriction' => $restriction?->presentPublic(),
            'blocker' => $restriction ? $this->appeals->blockerFor($account, $restriction) : [
                'code' => 'no_restriction', 'message' => 'Your account has no active pause or suspension, so there is nothing to appeal.',
            ],
            'remediation_options' => collect(self::REMEDIATION)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'rules' => [
                'cooldown_days' => $this->appeals->cooldownDays(),
                'max_per_restriction' => $this->appeals->maxPerRestriction(),
                'target_response_business_days' => (int) config('policies.appeals.target_response_business_days', 2),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'restriction_id' => ['required', 'integer'],
            'cause' => ['required', 'string', 'min:40', 'max:5000'],
            'remediation' => ['required', 'array', 'min:1'],
            'remediation.*' => ['string', Rule::in(array_keys(self::REMEDIATION))],
            'consent_evidence' => ['nullable', 'string', 'max:5000'],
            'accept_policy' => ['required', 'accepted'],
        ], [
            'cause.min' => 'Please explain what happened and what you changed (at least 40 characters).',
            'remediation.required' => 'Tick at least one step you have taken.',
            'accept_policy.accepted' => 'You must agree to follow the Acceptable Use Policy and Sending Rules.',
        ]);

        $account = $request->account();
        $restriction = AccountRestriction::where('user_id', $account->id)->find($data['restriction_id']);
        if (! $restriction) {
            return response()->json(['error' => 'restriction_not_found', 'message' => 'That restriction does not belong to this account.'], 404);
        }

        $appeal = $this->appeals->submit($account, $request->user(), $restriction, [
            'cause' => $data['cause'],
            'remediation' => array_values(array_unique($data['remediation'])),
            'consent_evidence' => $data['consent_evidence'] ?? null,
        ]);

        return response()->json(['data' => $appeal->load('restriction')->present(true)], 201);
    }

    public function show(Request $request, int $appeal): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $appeal)->load('restriction', 'messages.author:id,name,email', 'submitter:id,name')->present(true)]);
    }

    public function reply(Request $request, int $appeal): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']]);
        $row = $this->find($request, $appeal);

        $this->appeals->reply($row, $request->user(), $data['body'], false);

        return response()->json(['data' => $row->fresh()->load('restriction', 'messages.author:id,name,email')->present(true)]);
    }

    public function withdraw(Request $request, int $appeal): JsonResponse
    {
        $row = $this->appeals->withdraw($this->find($request, $appeal), $request->user());

        return response()->json(['data' => $row->load('restriction')->present()]);
    }

    protected function find(Request $request, int $id): Appeal
    {
        return Appeal::where('user_id', $request->account()->id)->findOrFail($id);
    }
}
