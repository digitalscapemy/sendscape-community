<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\QuotaCounter;
use App\Models\User;
use App\Services\CustomSendingLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Account endpoints of the public API (2026-12-05):
 *
 *   GET /v1/usage                         Resend's usage API: quotas and limits in one call
 *   GET /v1/account/limit/custom          Mailgun's custom sending limit
 *   PUT /v1/account/limit/custom          set or lower it {limit: int} (raise/clear: dashboard only)
 *   PUT /v1/account/limit/custom/enable   403: re-enabling is dashboard only
 */
class AccountApiController extends Controller
{
    public function usage(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tz = $user->quotaTimezone();

        return response()->json([
            'emails' => [
                'daily' => [
                    'used' => QuotaCounter::currentDayCount($user),
                    'limit' => $user->effectiveDailyLimit(),
                    'resets_at' => now()->setTimezone($tz)->addDay()->startOfDay()->toIso8601String(),
                ],
                'monthly' => [
                    'used' => QuotaCounter::currentMonthCount($user),
                    'limit' => $user->effectiveMonthlyLimit(),
                    // Pay-as-you-go blocks bought this period, already usable.
                    'extra' => QuotaCounter::currentMonthExtra($user),
                    'resets_at' => QuotaCounter::monthResetsOn($user)->toIso8601String(),
                ],
            ],
            'pay_as_you_go' => [
                'enabled' => (bool) $user->allow_email_overage,
                'cap_percent' => (int) $user->overage_cap_percent,
            ],
            'custom_limit' => $this->customLimit($user),
            'contacts' => ['used' => $user->contacts()->count(), 'limit' => (int) $user->contact_limit],
            'domains' => ['used' => $user->domains()->count(), 'limit' => (int) $user->domain_limit],
            // The send endpoint's flood cap (throttle:send), per account.
            'rate_limit' => ['limit' => 600, 'duration' => '60s'],
        ]);
    }

    public function showCustomLimit(Request $request): JsonResponse
    {
        return response()->json($this->customLimit($request->user()));
    }

    public function setCustomLimit(Request $request, CustomSendingLimit $limits): JsonResponse
    {
        $data = $request->validate([
            'limit' => ['present', 'nullable', 'integer', 'min:1', 'max:100000000'],
        ]);

        // The cap is a guard against a leaked key, so a key may only tighten
        // it: add one, or lower the current one. Raising or clearing it is a
        // dashboard action (signed-in human, SecurityLog'd there too).
        $current = $request->user()->custom_monthly_limit;
        if ($data['limit'] === null || ($current !== null && $data['limit'] > $current)) {
            return $this->dashboardOnly('An API key can only set or lower the custom sending limit. Raise or remove it in the dashboard.');
        }

        $limits->set($request->user(), $data['limit']);

        return response()->json($this->customLimit($request->user()->fresh()));
    }

    public function enableCustomLimit(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->custom_monthly_limit === null) {
            return response()->json(['error' => 'no_custom_limit', 'message' => 'No custom sending limit is set.'], 422);
        }

        // Re-enabling lets sending run past the cap - exactly what a leaked
        // key would want - so it stays with the signed-in owner.
        return $this->dashboardOnly('Sending past the custom limit can only be re-enabled in the dashboard.');
    }

    protected function dashboardOnly(string $message): JsonResponse
    {
        return response()->json(['error' => 'custom_limit_dashboard_only', 'message' => $message], 403);
    }

    protected function customLimit(User $user): array
    {
        return CustomSendingLimit::present($user);
    }
}
