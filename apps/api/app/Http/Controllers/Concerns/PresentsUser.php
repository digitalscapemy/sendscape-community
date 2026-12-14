<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;

/**
 * The single serialization surface for a user's own account - shared by
 * auth responses and the settings endpoints so the frontend's cached user
 * always has the same shape.
 */
trait PresentsUser
{
    protected function presentUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->email_verified_at !== null,
            'under_review' => $user->isHeld(),
            'avatar' => $user->avatar,
            'plan' => $user->plan,
            'plan_expires_at' => $user->plan_expires_at?->toIso8601String(),
            'daily_limit' => $user->daily_limit,
            'monthly_limit' => $user->monthly_limit,
            'domain_limit' => $user->domain_limit,
            'contact_limit' => $user->contact_limit,
            'is_paused' => $user->is_paused,
            'paused_reason' => $user->paused_reason,
            // Limited mode: the SPA shows only Health and Appeals.
            'is_suspended' => $user->isSuspended(),
            'suspended_reason' => $user->suspended_reason,
            'is_superadmin' => (bool) $user->is_superadmin,
            // Google-only accounts have a null password; the Settings page
            // uses this to offer "set password" instead of "change password".
            'has_password' => ! is_null($user->password),
            // Display preferences. The frontend needs these before the first
            // dashboard render, which is why they ride the auth response
            // rather than sitting behind their own endpoint - see
            // setDateConfig() in src/lib/dates.js.
            'timezone' => $user->timezone,
            'time_format' => $user->time_format,
            // When the DAILY quota resets (midnight here). Null = not chosen
            // yet: the dashboard shows a required popup. Locked once set.
            'quota_timezone' => $user->quota_timezone,
            // ISO country confirmed with it (popup: country first, zone follows).
            'country' => $user->country,
            // Enrolled AND confirmed - a bare secret gates nothing.
            'two_factor_enabled' => $user->hasTwoFactor(),
            // Nested so the Settings page can map it straight onto its toggle
            // rows. Shipping it here rather than behind its own endpoint is
            // what lets that page render with no fetch at all.
            'notifications' => [
                'operational' => (bool) $user->notify_operational,
                // Always true - surfaced so the UI can render a locked row
                // without hardcoding the fact that there is no column.
                'security' => true,
                'product_news' => (bool) $user->notify_product_news,
                'usage_digest' => (bool) $user->notify_usage_digest,
                'policy_updates' => (bool) ($user->notify_policy_updates ?? true),
            ],
        ];
    }
}
