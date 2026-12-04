<?php

namespace App\Contracts;

use App\Models\User;

/**
 * Edition code that owns data of its own about an account (Cloud: billing,
 * the affiliate program, appeals) takes part in deleting that account
 * through this, instead of AccountPurger naming its tables.
 *
 * Tag implementations with AccountHooks::TAG. Extend BaseAccountHook to
 * implement only the steps you need.
 */
interface AccountHook
{
    /**
     * Why the customer may NOT delete the account from the dashboard right
     * now (shown as the 403 message), or null to allow it.
     */
    public function deletionBlocker(User $user): ?string;

    /**
     * Network or provider work done BEFORE the purge transaction (cancel a
     * card subscription, ...). Best effort: must never throw.
     */
    public function beforePurge(User $user): void;

    /** Delete or close this hook's rows; runs inside the purge transaction. */
    public function purging(User $user): void;

    /**
     * True when this hook holds records that must outlive the account (money
     * that moved), so the users row is kept as a tombstone instead of being
     * hard-deleted.
     */
    public function keepsTombstone(User $user): bool;

    /**
     * Extra users-row attributes to write on the tombstone (inside the
     * transaction), e.g. zeroing a balance.
     *
     * @return array<string, mixed>
     */
    public function tombstoneAttributes(User $user): array;
}
