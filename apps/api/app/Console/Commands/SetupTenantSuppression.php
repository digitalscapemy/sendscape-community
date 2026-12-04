<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SesClient;
use App\Services\TenantProvisioner;
use Aws\Exception\AwsException;
use Illuminate\Console\Command;

/**
 * Give every existing tenant its own SES suppression list (scope TENANT), so
 * one customer's bounces stop blocking the address for every other customer.
 * --migrate then copies each user's local bounce/complaint rows onto their
 * tenant list and drops them from the shared account list; --scope=ACCOUNT is
 * the rollback. Idempotent (Put upserts, Delete tolerates NotFound), paced to
 * the ~1 req/s suppression API. Order matters and is fixed here: scope first,
 * entries second - between the two, SendCore's own rail still refuses every
 * known-bad address, so there is no window where one gets mail.
 */
class SetupTenantSuppression extends Command
{
    protected $signature = 'ses:tenants:suppression
                            {--dry-run : Print what would be done without calling SES}
                            {--scope=TENANT : TENANT (own list) or ACCOUNT (shared list - the rollback)}
                            {--migrate : Copy each user\'s bounce/complaint rows onto their tenant list and drop them from the account list}
                            {--user= : Only this user id}
                            {--pace=1100 : Milliseconds between SES calls}';

    protected $description = 'Give every tenant its own SES suppression list (or revert), optionally migrating existing entries';

    protected int $calls = 0;

    public function handle(SesClient $ses, TenantProvisioner $provisioner): int
    {
        $scope = strtoupper((string) $this->option('scope'));
        if (! in_array($scope, ['TENANT', 'ACCOUNT'], true)) {
            $this->error('--scope must be TENANT or ACCOUNT.');

            return self::FAILURE;
        }
        if (! config('services.ses.account_id')) {
            $this->error('AWS_ACCOUNT_ID must be set.');

            return self::FAILURE;
        }
        $migrate = (bool) $this->option('migrate');
        if ($migrate && $scope !== 'TENANT') {
            $this->error('--migrate only makes sense with --scope=TENANT.');

            return self::FAILURE;
        }

        $stamp = $scope === 'TENANT' ? 'TENANT' : null;
        $users = User::whereNotNull('ses_tenant_at')
            ->when($this->option('user') !== null, fn ($q) => $q->where('id', (int) $this->option('user')))
            ->orderBy('id')
            ->get();
        $toScope = $users->filter(fn (User $u) => $u->ses_suppression_scope !== $stamp);
        $rowsByUser = $migrate
            ? $users->mapWithKeys(fn (User $u) => [$u->id => $u->suppressions()->whereIn('reason', ['bounce', 'complaint'])->count()])
            : collect();

        $this->info("Suppression scope: {$scope}");
        $this->line("Tenants to update: {$toScope->count()} of {$users->count()}");
        if ($migrate) {
            $this->line("Rows to migrate (bounce/complaint, per user): {$rowsByUser->sum()}");
        }

        if ($this->option('dry-run')) {
            foreach ($toScope as $user) {
                $this->line("  would scope {$user->sesTenantName()} -> {$scope}");
            }
            if ($migrate) {
                foreach ($users as $user) {
                    $this->line("  would migrate {$user->sesTenantName()}: {$rowsByUser[$user->id]} row(s)");
                }
            }
            $this->warn('Dry run - nothing called. Re-run without --dry-run to apply.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($toScope as $user) {
            $this->pace();
            try {
                $this->withRetry(fn () => $provisioner->scopeSuppression($user, $scope));
                $this->line("  ✓ {$user->sesTenantName()} -> {$scope}");
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("  ! {$user->sesTenantName()} (user {$user->id}): {$e->getMessage()}");
            }
        }

        if ($migrate) {
            foreach ($users as $user) {
                if ($user->fresh()->ses_suppression_scope !== 'TENANT') {
                    $this->warn("  ! {$user->sesTenantName()}: not tenant-scoped, rows left on the account list");

                    continue;
                }
                [$copied, $released, $kept] = $this->migrate($ses, $user);
                $failed += $kept;
                $this->line("  ✓ {$user->sesTenantName()}: copied {$copied}, released {$released} from the account list, failed {$kept}");
            }
        }

        $this->info(sprintf('%d tenant(s) scoped, %d failed.', $toScope->count() - min($failed, $toScope->count()), $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Tenant list first, account list second: a row whose copy failed stays on
     * the account list, so nobody loses protection because SES throttled.
     *
     * @return array{0: int, 1: int, 2: int} copied, released, failed
     */
    protected function migrate(SesClient $ses, User $user): array
    {
        $copied = $released = $failed = 0;
        $rows = $user->suppressions()->whereIn('reason', ['bounce', 'complaint'])->orderBy('id')->get();

        foreach ($rows as $row) {
            $this->pace();
            if (! $ses->suppress($row->address, $row->reason, $user->sesTenantName())) {
                $failed++;

                continue;
            }
            $copied++;
            $this->pace();
            if ($ses->unsuppress($row->address, null)) {
                $released++;
            } else {
                $failed++;
            }
        }

        return [$copied, $released, $failed];
    }

    protected function pace(): void
    {
        if ($this->calls++ > 0 && (int) $this->option('pace') > 0) {
            usleep((int) $this->option('pace') * 1000);
        }
    }

    /** One retry after a throttle; anything else propagates to the per-user warning. */
    protected function withRetry(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'TooManyRequestsException') {
                throw $e;
            }
            sleep(2);

            return $fn();
        }
    }
}
