<?php

namespace App\Console\Commands;

use App\Models\Appeal;
use App\Models\Domain;
use App\Services\DomainLifecycle;
use App\Services\SecurityLog;
use App\Services\SuspendedDomainRelease;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Take a suspended account's domains out of SES once the suspension has
 * lasted the grace period (config/domains.php), so they stop counting against
 * the per-region identity cap. The domains stay on the account
 * (SuspendedDomainRelease explains what is kept and how they come back).
 *
 * Skipped: accounts suspended for less than the grace period, accounts with
 * an appeal still open (pending or needs_info - the answer may be "lift it"),
 * purged accounts (AccountPurger owns those) and superadmins.
 *
 * Idempotent and self-healing like domains:prune-unverified: released rows
 * are marked and never picked again, a row SES refused stays unmarked and is
 * retried next run, and each row is re-read before acting so a suspension
 * lifted since the query ran is honoured.
 */
class ReleaseSuspendedDomains extends Command
{
    protected $signature = 'domains:release-suspended
        {--dry-run : List what would be released, change nothing}
        {--limit= : Domains per run (default config domains.suspended_release_batch)}
        {--pace=1000 : Milliseconds between domains (SES identity APIs are rate-limited)}';

    protected $description = 'Release the SES identities of accounts suspended past the grace period';

    public function handle(SuspendedDomainRelease $release, SecurityLog $security): int
    {
        $days = DomainLifecycle::suspendedReleaseDays();

        if ($days <= 0) {
            $this->info('Release is off (superadmin > Domain cleanup: 0 days).');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry-run');
        $limit = max(1, (int) ($this->option('limit') ?: config('domains.suspended_release_batch', 100)));
        $pace = max(0, (int) $this->option('pace'));
        $cutoff = now()->subDays($days);

        $due = Domain::query()
            ->whereNull('ses_released_at')
            ->whereHas('user', fn (Builder $q) => $this->eligible($q, $cutoff))
            ->with('user')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $released = 0;
        $failed = 0;

        foreach ($due as $i => $domain) {
            $this->line("  - {$domain->domain} (#{$domain->id}, user #{$domain->user_id}, suspended {$domain->user->suspended_at})");

            if ($dry) {
                continue;
            }

            // Re-read: the suspension may have been lifted (or an appeal
            // opened) since the query ran.
            $domain = Domain::whereKey($domain->id)
                ->whereNull('ses_released_at')
                ->whereHas('user', fn (Builder $q) => $this->eligible($q, $cutoff))
                ->with('user')
                ->first();

            if (! $domain) {
                continue;
            }

            if ($i > 0 && $pace > 0) {
                usleep($pace * 1000);
            }

            try {
                $release->release($domain, $domain->user);
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('Releasing a suspended account domain failed', [
                    'domain' => $domain->domain,
                    'domain_id' => $domain->id,
                    'error' => $e->getMessage(),
                ]);
                $this->warn("    failed: {$e->getMessage()}");

                continue;
            }

            $released++;

            $security->record('domain.ses_released', $domain->user, [
                'domain' => $domain->domain,
                'domain_id' => $domain->id,
                'suspended_at' => $domain->user->suspended_at?->toIso8601String(),
            ]);
        }

        $this->info($dry
            ? "Dry run - {$due->count()} domain(s) would be released. Nothing changed."
            : "Released {$released}, failed {$failed}.");

        $this->warnNearCap();

        return self::SUCCESS;
    }

    protected function eligible(Builder $q, $cutoff): Builder
    {
        return $q->whereNotNull('suspended_at')
            ->where('suspended_at', '<=', $cutoff)
            ->whereNull('purged_at')
            ->where('is_superadmin', false)
            ->whereDoesntHave('appeals', fn (Builder $a) => $a->whereIn('status', Appeal::OPEN));
    }

    /**
     * SES caps identities per region; tell the operator before the cap, not
     * at it. Counted from our rows (one identity per distinct name + region
     * we have not released) - an estimate, but free, unlike paging through
     * ListEmailIdentities every hour.
     */
    protected function warnNearCap(): void
    {
        $threshold = (int) config('domains.ses_identity_warn_at', 8000);

        if ($threshold <= 0) {
            return;
        }

        $perRegion = Domain::query()
            ->whereNull('ses_released_at')
            ->select('region', DB::raw('count(distinct domain) as identities'))
            ->groupBy('region')
            ->pluck('identities', 'region');

        foreach ($perRegion as $region => $count) {
            $this->line("  SES identities in {$region}: ~{$count}");

            if ($count >= $threshold) {
                Log::warning("SES identities in {$region} at ~{$count} (warn at {$threshold}; default SES cap 10,000)", [
                    'region' => $region,
                    'identities' => $count,
                ]);
            }
        }
    }
}
