<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Services\SesClient;
use Illuminate\Console\Command;

/**
 * Registers the SNS notification topics (Bounce/Complaint/Delivery) on every
 * domain identity that doesn't have them yet. One-time backfill for rows that
 * predate the automatic wiring in DomainController@store, and the safety net
 * for any row whose put failed at creation. Identity-level SES state, so a
 * domain shared by several rows only needs one successful put - but re-putting
 * is idempotent and cheap, so no dedup is attempted.
 */
class SyncDomainNotifications extends Command
{
    protected $signature = 'domains:sync-notifications {--force : Re-put topics even on already-configured rows}';

    protected $description = 'Register SNS notification topics on SES for domains missing them';

    public function handle(SesClient $ses): int
    {
        // Released rows have no identity to configure (domains:release-suspended).
        $domains = Domain::whereNull('ses_released_at')->when(! $this->option('force'),
            fn ($q) => $q->whereNull('ses_notifications_at')
        )->get();

        $this->info("Syncing notification topics for {$domains->count()} domain(s)...");

        $failed = 0;

        foreach ($domains as $domain) {
            try {
                // SetIdentityNotificationTopic is aggressively rate-limited
                // (3 calls per domain; a 6-domain backfill got throttled in
                // prod on 2026-07-27) - pace the loop instead of blasting.
                if (! $domains->first()->is($domain)) {
                    sleep(1);
                }

                if ($ses->forRegion($domain->region)->setNotificationTopics($domain->domain)) {
                    $domain->update(['ses_notifications_at' => now()]);
                    $this->line("  ✓ {$domain->domain}");
                } else {
                    $failed++;
                    $this->warn("  ! {$domain->domain}: skipped (SNS_TOPIC_ARN not configured)");
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("  ! {$domain->domain}: {$e->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
