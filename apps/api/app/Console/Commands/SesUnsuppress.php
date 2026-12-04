<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SesClient;
use Illuminate\Console\Command;

/**
 * Drop addresses from a SES suppression list - the shared account-level one
 * by default, or a user's own tenant list with --user - paced to the API's
 * ~1 request/second limit. For addresses whose local suppression row is
 * already gone (a release run that got throttled, a dashboard removal from
 * before unsuppress() existed) - nothing here touches our own tables.
 */
class SesUnsuppress extends Command
{
    protected $signature = 'ses:unsuppress
                            {addresses?* : Email addresses}
                            {--file= : File with one address per line}
                            {--user= : Target this user\'s own tenant list instead of the account-level list}
                            {--pace=1100 : Milliseconds between SES calls}';

    protected $description = 'Remove addresses from the SES account-level suppression list';

    public function handle(SesClient $ses): int
    {
        $addresses = array_map('strtolower', array_map('trim', $this->argument('addresses') ?? []));
        if ($this->option('file')) {
            $lines = @file($this->option('file'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                $this->error('Cannot read '.$this->option('file'));

                return self::FAILURE;
            }
            $addresses = array_merge($addresses, array_map('strtolower', array_map('trim', $lines)));
        }
        $addresses = array_values(array_unique(array_filter($addresses, fn ($a) => filter_var($a, FILTER_VALIDATE_EMAIL))));

        if (! $addresses) {
            $this->error('No valid addresses given.');

            return self::FAILURE;
        }

        $tenant = null;
        if ($this->option('user') !== null) {
            $user = User::find((int) $this->option('user'));
            if (! $user) {
                $this->error('No such user.');

                return self::FAILURE;
            }
            $tenant = $user->sesSuppressionTenant();
            if (! $tenant) {
                $this->error("User {$user->id} is on the shared account list (ses_suppression_scope is not TENANT) - omit --user.");

                return self::FAILURE;
            }
            $this->line("Tenant list: {$tenant}");
        }

        $failed = [];
        foreach ($addresses as $i => $address) {
            if ($i > 0 && (int) $this->option('pace') > 0) {
                usleep((int) $this->option('pace') * 1000);
            }
            if ($ses->unsuppress($address, $tenant)) {
                $this->line("ok      {$address}");
            } else {
                $failed[] = $address;
                $this->line("FAILED  {$address}");
            }
        }

        $this->info(sprintf('%d of %d removed from the SES %s suppression list.', count($addresses) - count($failed), count($addresses), $tenant ? 'tenant' : 'account'));
        if ($failed) {
            $this->warn('Re-run for: '.implode(' ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
