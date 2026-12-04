<?php

namespace App\Contracts;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where an account's sending allowances come from, beyond the limit columns on
 * the users row itself.
 *
 * Core binds InstanceQuota: limits are whatever the instance admin set on the
 * account, nothing is ever sold, and marketing mail carries no platform
 * branding. An edition package rebinds this to price allowances (plans,
 * vouchers, overage bought from a balance).
 *
 * The limit columns (daily_limit, monthly_limit, domain_limit, seat_limit,
 * webhook_limit, contact_limit) stay the single thing SendCore and the
 * dashboard read; this contract only decides how they start, what may
 * temporarily sit on top of them, and what happens at the monthly ceiling.
 */
interface QuotaPolicy
{
    /**
     * Limit columns a brand-new account starts with. Columns the caller set
     * explicitly (factories, tests, an admin creating the user) are kept, and
     * any column left out keeps the users-table default.
     *
     * @return array<string, int>
     */
    public function signupLimits(User $user): array;

    /**
     * A temporary allowance above the account's own limits: the effective cap
     * is max(column, boost). Zero = none.
     *
     * @return array{daily: int, monthly: int}
     */
    public function boost(User $user): array;

    /**
     * The boost as the dashboard and the instance admin show it, or null when
     * there is none.
     *
     * @return array<string, mixed>|null
     */
    public function presentBoost(User $user): ?array;

    /**
     * Price, in the account's minor currency unit, of one block of extra
     * monthly sends when the monthly cap is reached; null when the account
     * cannot buy past its cap (the send is refused as usual).
     */
    public function overageBlockPrice(User $user): ?int;

    /**
     * Pay for one block of $emails extra sends. $lockedUser is already locked
     * for update inside the reserving transaction. False = cannot pay, and the
     * send is refused.
     */
    public function chargeOverageBlock(User $lockedUser, int $priceCents, int $emails): bool;

    /** Monthly cap on marketing sends (broadcasts + automations), or null for none. */
    public function marketingSendCap(User $user): ?int;

    /** Whether this account's marketing mail carries the platform's "sent with" line. */
    public function brandsMarketingMail(User $user): bool;

    /**
     * Send-log retention for logs:prune, as groups that together cover every
     * account: [scope on a users query, days]. Null refuses to prune at all,
     * for when the retention source cannot be read and guessing could delete
     * history someone is owed.
     *
     * @return list<array{0: \Closure(Builder): mixed, 1: int}>|null
     */
    public function logRetention(): ?array;
}
