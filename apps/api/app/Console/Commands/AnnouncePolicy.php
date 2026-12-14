<?php

namespace App\Console\Commands;

use App\Services\PolicyAnnouncer;
use App\Support\Policies;
use Illuminate\Console\Command;

/**
 * Email every customer that a policy changed.
 *
 *   php artisan policy:announce aup --summary="Clearer rules on purchased lists." --dry-run
 *   php artisan policy:announce terms aup sending enforcement --summary="..."
 *
 * Several policies go out as ONE email listing them all.
 *
 * Bump the version in config/policies.php FIRST: the once-only claim is per
 * version, so re-running for the same version only reaches people who were
 * not mailed yet.
 */
class AnnouncePolicy extends Command
{
    protected $signature = 'policy:announce {policies* : one or more of terms, aup, sending, enforcement} {--summary= : What changed, shown in the email} {--dry-run : Count recipients, send nothing}';

    protected $description = 'Email every customer that a policy was updated';

    public function handle(PolicyAnnouncer $announcer): int
    {
        $policies = array_values(array_unique((array) $this->argument('policies')));
        foreach ($policies as $policy) {
            if (! Policies::exists($policy)) {
                $this->error("Unknown policy [{$policy}]. Known: ".implode(', ', array_keys(Policies::all())));

                return self::FAILURE;
            }
        }

        $summary = trim((string) $this->option('summary'));
        if ($summary === '' && ! $this->option('dry-run')) {
            $this->error('--summary is required: tell customers what changed.');

            return self::FAILURE;
        }

        $result = $announcer->announce($policies, $summary, null, (bool) $this->option('dry-run'));
        $label = implode(', ', array_map(fn ($p) => Policies::get($p)['name'].' v'.Policies::version($p), $policies));

        if ($this->option('dry-run')) {
            $this->info("Dry run: {$label} would go to {$result['recipients']} account(s), in one email each.");

            return self::SUCCESS;
        }

        $this->info("{$label}: queued {$result['queued']} email(s) to {$result['recipients']} eligible account(s).");

        return self::SUCCESS;
    }
}
