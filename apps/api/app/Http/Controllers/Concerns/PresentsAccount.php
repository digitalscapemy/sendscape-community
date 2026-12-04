<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Membership;
use App\Models\User;
use App\Support\Roles;

/**
 * The ACCOUNT half of an auth response, beside PresentsUser's person half.
 *
 * Plan, limits and pause state describe the account; name, email and
 * credentials describe the human. Keeping the two apart is what stops a member
 * switched into someone else's account seeing their own quota under that
 * account's name.
 */
trait PresentsAccount
{
    protected function presentAccount(User $account, ?Membership $membership = null): array
    {
        $role = $membership?->role ?? Roles::OWNER;

        return [
            'id' => $account->id,
            'name' => $account->name,
            'avatar' => $account->avatar,
            'plan' => $account->plan,
            'plan_expires_at' => $account->plan_expires_at?->toIso8601String(),
            'daily_limit' => $account->daily_limit,
            'monthly_limit' => $account->monthly_limit,
            'domain_limit' => $account->domain_limit,
            'contact_limit' => $account->contact_limit,
            'seat_limit' => $account->seat_limit,
            'webhook_limit' => $account->webhook_limit,
            'marketing_plan' => $account->marketing_plan,
            'is_paused' => $account->is_paused,
            'paused_reason' => $account->paused_reason,
            'role' => $role,
            'is_owner' => $role === Roles::OWNER,
            // Resolved server-side so the SPA never re-implements the role
            // matrix - the same discipline that makes PresentsUser the single
            // serialization surface for the person.
            'abilities' => Roles::abilitiesFor($role),
        ];
    }

    /** Every account this person may act as, for the switcher. */
    protected function presentAccountList(User $user): array
    {
        return Membership::query()
            ->with('account:id,name,avatar,purged_at,suspended_at')
            ->where('member_user_id', $user->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->get()
            // Suspended accounts are hidden too - ResolveAccount refuses them.
            ->filter(fn (Membership $m) => $m->account && ! $m->account->isPurged() && ! $m->account->isSuspended())
            ->map(fn (Membership $m) => [
                'id' => $m->account->id,
                'name' => $m->account->name,
                'avatar' => $m->account->avatar,
                'role' => $m->role,
                'is_you' => $m->account_user_id === $user->id,
            ])
            ->values()
            ->all();
    }
}
