<?php

namespace App\Support;

use App\Contracts\QuotaPolicy;
use App\Models\User;

/**
 * The self-hosted quota: each account's limits are what the instance admin
 * set (new accounts start from config/quota.php), nothing is for sale, and
 * marketing mail is never branded.
 */
class InstanceQuota implements QuotaPolicy
{
    public function signupLimits(User $user): array
    {
        return array_map('intval', array_filter(
            (array) config('quota.defaults', []),
            fn ($value) => $value !== null && $value !== '',
        ));
    }

    public function boost(User $user): array
    {
        return ['daily' => 0, 'monthly' => 0];
    }

    public function presentBoost(User $user): ?array
    {
        return null;
    }

    public function overageBlockPrice(User $user): ?int
    {
        return null;
    }

    public function chargeOverageBlock(User $lockedUser, int $priceCents, int $emails): bool
    {
        return false;
    }

    public function marketingSendCap(User $user): ?int
    {
        return null;
    }

    public function brandsMarketingMail(User $user): bool
    {
        return false;
    }

    public function logRetention(): ?array
    {
        return [[fn ($users) => $users, max(1, (int) config('quota.log_retention_days', 30))]];
    }
}
