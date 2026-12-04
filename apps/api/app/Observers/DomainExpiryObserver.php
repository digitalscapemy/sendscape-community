<?php

namespace App\Observers;

use App\Models\Domain;
use App\Services\DomainLifecycle;

/**
 * Keeps `domains.auto_delete_at` right on every write path (customer add,
 * re-add, superadmin add, verify, the 5-minute poll, account transfer)
 * without each of them having to remember it.
 *
 *  - a new row, or a re-added (restored) one, gets a fresh deadline;
 *  - the moment a row is verified the deadline is cleared, and nothing ever
 *    sets it again short of the customer deleting and re-adding the domain.
 *
 * See config/domains.php and domains:prune-unverified.
 */
class DomainExpiryObserver
{
    public static function ttlDays(): int
    {
        return DomainLifecycle::unverifiedTtlDays();
    }

    public function creating(Domain $domain): void
    {
        if (! $domain->isVerified() && self::ttlDays() > 0) {
            $domain->auto_delete_at ??= now()->addDays(self::ttlDays());
        }
    }

    public function saving(Domain $domain): void
    {
        if ($domain->isVerified()) {
            $domain->auto_delete_at = null;
        }
    }

    /**
     * A re-add restores the soft-deleted row and only THEN resets it to
     * pending, so at this point it may still carry its old "verified" status
     * (which saving() would have used to clear the deadline). Set it quietly
     * afterwards; the pending update that follows keeps it.
     */
    public function restored(Domain $domain): void
    {
        if (self::ttlDays() <= 0) {
            return;
        }

        $domain->forceFill(['auto_delete_at' => now()->addDays(self::ttlDays())])->saveQuietly();
    }
}
