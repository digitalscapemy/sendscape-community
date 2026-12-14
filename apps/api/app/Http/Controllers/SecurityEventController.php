<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PerPage;
use App\Models\SecurityEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's own security activity feed.
 *
 * The same table also carries platform-operator actions, so what a customer
 * may see is an explicit ALLOW-LIST rather than a `visible_to_user` column or
 * a deny-list: a new internal event added later must not leak into a
 * customer's feed just because nobody remembered to exclude it.
 */
class SecurityEventController extends Controller
{
    use PerPage;

    /**
     * Events a customer sees on their own account.
     *
     * Operator actions ARE included, rendered as "Sendscape support". Hiding
     * the fact that a platform operator paused your account or changed your
     * limits is the wrong default for something called a security log, and
     * showing it is the PDPA-friendly posture.
     */
    private const CUSTOMER_VISIBLE = [
        'account.created',
        'auth.login',
        'auth.login_failed',
        'two_factor.failed',
        'two_factor.locked',
        'password.changed',
        'password.set',
        'profile.updated',
        'preferences.updated',
        'quota_timezone.set',
        'admin.quota_timezone_changed',
        'api_key.created',
        'api_key.revoked',
        'smtp_credential.created',
        'smtp_credential.deleted',
        'webhook.created',
        'webhook.updated',
        'webhook.deleted',
        'webhook.secret_rotated',
        'webhook.disabled',
        'domain.inbound_enabled',
        'domain.inbound_disabled',
        'domain.auto_removed',
        'domain.ses_released',
        'admin.user_paused',
        'admin.user_unpaused',
        'admin.review_closed',
        'account.self_resumed',
        'account.custom_limit_reached',
        'account.custom_limit_updated',
        'account.custom_limit_reenabled',
        'billing.overage_cap_changed',
        'domain.disabled',
        'broadcast.resumed',
        'admin.domain_reenabled',
        'admin.plan_changed',
        'admin.limits_changed',
        'admin.email_verified',
        'admin.renamed',
        'admin.suspended',
        'admin.unsuspended',
        'admin.password_changed',
        'admin.password_reset_sent',
        'admin.domain_added',
        'admin.domain_removed',
        'admin.domain_region_moved',
        'admin.domain_tracking_changed',
        'admin.credits_adjusted',
        'billing.voucher_plan_granted',
        'admin.voucher_revoked',
        'billing.downgrade_scheduled',
        'billing.downgrade_cancelled',
        'appeal.submitted',
        'appeal.replied',
        'appeal.withdrawn',
        'admin.appeal_info_requested',
        'admin.appeal_approved',
        'admin.appeal_rejected',
        // Cloud brand verification (App\Services\BrandVerification).
        'brand.verification_required',
        'brand.authorization_submitted',
        'brand.authorization_updated',
        'brand.authorization_withdrawn',
        'admin.brand_authorization_approved',
        'admin.brand_authorization_rejected',
        'admin.brand_authorization_info_requested',
        'admin.brand_authorization_revoked',
    ];

    public function index(Request $request): JsonResponse
    {
        $events = SecurityEvent::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('event', self::CUSTOMER_VISIBLE)
            ->with('actor:id,name')
            ->latest('created_at')
            ->latest('id')
            ->paginate($this->perPage($request, 20));

        return response()->json($events->through(fn (SecurityEvent $e) => $e->present()));
    }
}
