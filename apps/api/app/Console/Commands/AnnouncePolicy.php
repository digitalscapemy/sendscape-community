<?php

namespace App\Console\Commands;

use App\Services\PolicyAnnouncer;
use App\Support\Policies;
use Illuminate\Console\Command;

/**
 * Email every customer that a policy changed.
 *
 *   php artisan policy:announce aup --summary="Clearer rules on purchased lists." --dry-run
 *
 * Bump the version in config/policies.php FIRST: the once-only claim is per
 * version, so re-running for the same version only reaches people who were
 * not mailed yet.
 */
class AnnouncePolicy extends Command
{
    protected $signature = 'policy:announce {policy : terms | aup | sending | enforcement} {--summary= : What changed, shown in the email} {--dry-run : Count recipients, send nothing}';

    protected $description = 'Email every customer that a policy was updated';

    public function handle(PolicyAnnouncer $announcer): int
    {
        $policy = (string) $this->argument('policy');
        if (! Policies::exists($policy)) {
            $this->error("Unknown policy [{$policy}]. Known: ".implode(', ', array_keys(Policies::all())));

            return self::FAILURE;
        }

        $summary = trim((string) $this->option('summary'));
        if ($summary === '' && ! $this->option('dry-run')) {
            $this->error('--summary is required: tell customers what changed.');

            return self::FAILURE;
        }

        $result = $announcer->announce($policy, $summary, null, (bool) $this->option('dry-run'));
        $p = Policies::get($policy);

        if ($this->option('dry-run')) {
            $this->info("Dry run: {$p['name']} v{$p['version']} would go to {$result['recipients']} account(s).");

            return self::SUCCESS;
        }

        $this->info("{$p['name']} v{$p['version']}: queued {$result['queued']} email(s) to {$result['recipients']} eligible account(s).");

        return self::SUCCESS;
    }
}
