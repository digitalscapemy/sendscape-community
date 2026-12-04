<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SesClient;
use Illuminate\Console\Command;

/**
 * What SES actually holds per tenant (identities, configuration sets, the
 * suppression scope) next to what our stamps claim - and therefore whether a
 * user's sends carry TenantName at all (SendCore: only when the user AND the
 * domain are stamped). Read-only. First run answers "are tenant sends live
 * in prod".
 */
class AuditSesTenants extends Command
{
    protected $signature = 'ses:tenants:audit {--pace=1100 : Milliseconds between SES calls}';

    protected $description = 'List each tenant\'s associated SES resources against our stamps';

    public function handle(SesClient $ses): int
    {
        if (! config('services.ses.account_id')) {
            $this->error('AWS_ACCOUNT_ID must be set.');

            return self::FAILURE;
        }

        $users = User::whereNotNull('ses_tenant_at')->with('domains')->orderBy('id')->get();
        $rows = [];

        foreach ($users as $user) {
            $this->pace();

            try {
                $resources = $ses->listTenantResources($user->sesTenantName());
            } catch (\Throwable $e) {
                $rows[] = [$user->id, $user->sesTenantName(), 'ERROR: '.$e->getMessage(), '', '', '', ''];

                continue;
            }

            $identities = $this->names($resources, ':identity/');
            $sets = $this->names($resources, ':configuration-set/');
            $stamped = $user->domains->whereNotNull('ses_tenant_at')->count();

            // SES's own answer next to our stamp - a mismatch means a stamp
            // written by an older deploy, or a scope changed in the console.
            $this->pace();
            $tenant = $ses->getTenant($user->sesTenantName());
            $suppression = $tenant === null ? '?' : ($tenant['suppression_scope'] ?? 'ACCOUNT');
            if ($tenant && $tenant['suppressed_reasons']) {
                $suppression .= ' ['.implode(', ', $tenant['suppressed_reasons']).']';
            }
            $suppression .= ' · stamp '.($user->ses_suppression_scope ?? '-');

            $rows[] = [
                $user->id,
                $user->sesTenantName(),
                implode(', ', $identities) ?: '-',
                implode(', ', $sets) ?: '-',
                "{$stamped}/{$user->domains->count()}".($user->ses_config_set ? " · set {$user->ses_config_set}" : ''),
                $stamped > 0 ? 'yes' : 'no',
                $suppression,
            ];
        }

        $this->table(['user', 'tenant', 'identities in SES', 'config sets in SES', 'domains stamped', 'sends carry tenant?', 'suppression'], $rows);

        // One greppable line per tenant as well (the table is for eyes).
        foreach ($rows as $row) {
            $this->line(sprintf('user=%s tenant=%s identities=%s sets=%s domains=%s tenant-sends=%s suppression=%s', ...$row));
        }

        try {
            $tenants = $ses->listTenants();
            $ours = $users->map(fn (User $u) => $u->sesTenantName())->all();
            $orphans = array_values(array_diff($tenants, $ours));
            $this->info(sprintf('SES tenants: %d, stamped users: %d%s', count($tenants), $users->count(), $orphans ? ' - not ours: '.implode(', ', $orphans) : ''));
        } catch (\Throwable $e) {
            $this->warn('ListTenants failed: '.$e->getMessage());
        }

        return self::SUCCESS;
    }

    protected int $calls = 0;

    protected function pace(): void
    {
        if ($this->calls++ > 0 && (int) $this->option('pace') > 0) {
            usleep((int) $this->option('pace') * 1000);
        }
    }

    /**
     * Classify by the ARN, not ResourceType: on the wire SES answers the
     * lowercase `identity` / `configuration-set`, while the SDK model (and
     * the Filter parameter) speak `EMAIL_IDENTITY` / `CONFIGURATION_SET` -
     * the first prod run matched nothing and printed "-" for every tenant.
     *
     * @param  array<int, array{type: string, arn: string}>  $resources
     * @return array<int, string>
     */
    protected function names(array $resources, string $marker): array
    {
        $names = [];
        foreach ($resources as $resource) {
            $pos = strpos($resource['arn'], $marker);
            if ($pos !== false) {
                $names[] = substr($resource['arn'], $pos + strlen($marker));
            }
        }

        return $names;
    }
}
