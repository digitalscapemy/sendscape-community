<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SesClient;
use App\Services\TenantProvisioner;
use Illuminate\Console\Command;

/**
 * Creates the SES tenant for every user with domains and associates each of
 * their domain identities with it. One-time backfill for rows that predate
 * the automatic wiring in DomainController@store, and the safety net for any
 * row whose SES call failed at creation. Paced (the SES admin APIs throttle
 * aggressively - lesson from the domains:sync-notifications backfill).
 */
class SyncSesTenants extends Command
{
    protected $signature = 'ses:sync-tenants {--force : Re-run even for already-stamped users/domains}';

    protected $description = 'Create SES tenants and associate domain identities for reputation isolation';

    public function handle(SesClient $ses, TenantProvisioner $provisioner): int
    {
        $force = (bool) $this->option('force');

        $users = User::has('domains')
            // Released rows have no identity to associate (domains:release-suspended).
            ->with(['domains' => fn ($q) => $q->whereNull('ses_released_at')->when(! $force, fn ($q) => $q->whereNull('ses_tenant_at'))])
            ->get()
            ->filter(fn (User $u) => $force || ! $u->ses_tenant_at || $u->domains->isNotEmpty());

        $this->info("Syncing SES tenants for {$users->count()} user(s)...");

        $failed = 0;
        $first = true;

        foreach ($users as $user) {
            if (! $first) {
                sleep(1);
            }
            $first = false;

            try {
                // Tenant + configuration-set association + both user stamps,
                // in every region this user has a domain in (tenants are
                // regional).
                $regions = $user->domains->pluck('region')->filter()->unique()->values()->all() ?: [null];
                foreach ($regions as $region) {
                    if (! $provisioner->ensure($user, region: $region)) {
                        $failed++;
                        $this->warn("  ! user {$user->id}: skipped (AWS_ACCOUNT_ID not configured)");

                        continue 2;
                    }
                }

                $this->line("  ✓ tenant {$user->sesTenantName()}".($user->ses_config_set ? " (set {$user->ses_config_set})" : ''));
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("  ! user {$user->id}: {$e->getMessage()}");

                continue;
            }

            foreach ($user->domains as $domain) {
                try {
                    if ($ses->forRegion($domain->region)->associateIdentityWithTenant($user->sesTenantName(), $domain->domain)) {
                        $domain->update(['ses_tenant_at' => now()]);
                        $this->line("    ✓ {$domain->domain}");
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    $this->warn("    ! {$domain->domain}: {$e->getMessage()}");
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
