<?php

namespace App\Console\Commands;

use App\Mail\DomainAutoRemoved;
use App\Mail\DomainExpiring;
use App\Models\Domain;
use App\Observers\DomainExpiryObserver;
use App\Services\DomainLifecycle;
use App\Services\DomainManager;
use App\Services\PlatformMailer;
use App\Services\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Warn about, then remove, domains that never verified (config/domains.php).
 *
 * Removal goes through DomainManager::remove() - the Delete button's path -
 * so the SES identity is deleted too, except when another account still
 * holds a row for the same domain (DomainTeardown's sharing rule: one
 * account's cleanup must never tear down another account's identity).
 *
 * Idempotent and self-healing: a missed run catches up on the next, the
 * warning is deduped per deadline (a re-added domain gets a new one), and a
 * removal that fails at SES leaves the row in place to be retried.
 */
class PruneUnverifiedDomains extends Command
{
    protected $signature = 'domains:prune-unverified {--dry-run : List what would be warned and removed, change nothing}';

    protected $description = 'Warn about and remove sending domains that were not verified in time';

    public function handle(DomainManager $domains, PlatformMailer $mailer, SecurityLog $security): int
    {
        $ttl = DomainExpiryObserver::ttlDays();

        if ($ttl <= 0) {
            $this->info('Auto-removal is off (superadmin > Domain cleanup: 0 days).');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry-run');
        $warnDays = DomainLifecycle::unverifiedWarningDays();

        $due = fn () => Domain::query()
            ->whereNotNull('auto_delete_at')
            ->where('verification_status', '!=', 'verified')
            ->with('user');

        // --- Warn -----------------------------------------------------------
        $warned = 0;

        if ($warnDays > 0) {
            $expiring = $due()
                ->where('auto_delete_at', '>', now())
                ->where('auto_delete_at', '<=', now()->addDays($warnDays))
                ->get();

            foreach ($expiring as $domain) {
                if (! $domain->user) {
                    continue;
                }

                $this->line("  ! {$domain->domain} (#{$domain->id}, user #{$domain->user_id}) removes {$domain->auto_delete_at}");

                if ($dry) {
                    continue;
                }

                // Keyed on the deadline: once per deadline, and a re-added
                // domain (new deadline) is warned again.
                $sent = $mailer->send(
                    $domain->user,
                    'domain.expiring',
                    new DomainExpiring($domain),
                    'domain:'.$domain->id.':expiring:'.$domain->auto_delete_at->timestamp,
                );

                $warned += $sent ? 1 : 0;
            }
        }

        // --- Remove ---------------------------------------------------------
        $removed = 0;
        $failed = 0;

        foreach ($due()->where('auto_delete_at', '<=', now())->get() as $domain) {
            $this->line("  - {$domain->domain} (#{$domain->id}, user #{$domain->user_id}) deadline {$domain->auto_delete_at}");

            if ($dry) {
                continue;
            }

            // Re-read: the customer may have verified since the query ran.
            $domain = $domain->fresh('user');

            if (! $domain || $domain->isVerified() || ! $domain->auto_delete_at || $domain->auto_delete_at->isFuture()) {
                continue;
            }

            // An ownerless row belongs to account deletion, not to this sweep.
            if (! $domain->user) {
                continue;
            }

            $deadline = $domain->auto_delete_at;

            try {
                $domains->remove($domain, $domain->user);
            } catch (\Throwable $e) {
                // Left in place; the next run retries. remove() deletes the
                // row only after SES agreed, so nothing is half-removed here.
                $failed++;
                Log::warning('Auto-removing unverified domain failed', [
                    'domain' => $domain->domain,
                    'domain_id' => $domain->id,
                    'error' => $e->getMessage(),
                ]);
                $this->warn("    failed: {$e->getMessage()}");

                continue;
            }

            $removed++;

            $security->record('domain.auto_removed', $domain->user, [
                'domain' => $domain->domain,
                'domain_id' => $domain->id,
                'deadline' => $deadline->toIso8601String(),
            ]);

            $mailer->send(
                $domain->user,
                'domain.removed',
                new DomainAutoRemoved($domain, $ttl),
                'domain:'.$domain->id.':removed:'.$deadline->timestamp,
            );
        }

        $this->info($dry
            ? 'Dry run - nothing changed.'
            : "Warned {$warned}, removed {$removed}, failed {$failed}.");

        return self::SUCCESS;
    }
}
