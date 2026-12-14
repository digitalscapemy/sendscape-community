<?php

namespace App\Http\Controllers;

use App\Services\CustomSendingLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sending controls (2026-12-05): the account's own monthly sending limit
 * (Mailgun's custom sending limit). The usage itself is on /v1/usage.
 */
class SendingControlsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->state($request)]);
    }

    /** PUT /sending-controls/custom-limit {limit: int|null} */
    public function setCustomLimit(Request $request, CustomSendingLimit $limits): JsonResponse
    {
        $data = $request->validate([
            'limit' => ['present', 'nullable', 'integer', 'min:1', 'max:100000000'],
        ]);

        $limits->set($request->account(), $data['limit'], $request->user());

        return response()->json(['data' => $this->state($request)]);
    }

    /** POST /sending-controls/custom-limit/enable */
    public function enableCustomLimit(Request $request, CustomSendingLimit $limits): JsonResponse
    {
        $account = $request->account();
        if ($account->custom_monthly_limit === null) {
            return response()->json(['error' => 'no_custom_limit', 'message' => 'No custom sending limit is set.'], 422);
        }

        $limits->reenable($account, $request->user());

        return response()->json(['data' => $this->state($request)]);
    }

    protected function state(Request $request): array
    {
        return ['custom_limit' => CustomSendingLimit::present($request->account())];
    }
}
