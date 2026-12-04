<?php

namespace App\Console\Commands;

use App\Rules\NotDisposableEmail;
use App\Services\DisposableDomains;
use Illuminate\Console\Command;

/**
 * Fetch the latest community list of disposable email domains into the
 * cache, so new throwaway providers are refused without a deploy. The bundled
 * copy in resources/data/disposable stays the fallback; refresh it in the repo
 * with --write now and then. Our own list (disposable-domains.txt) is never
 * touched by this command.
 *
 * A download that fails the sanity check is never stored - a broken list
 * could refuse real customers at signup.
 */
class UpdateDisposableDomains extends Command
{
    protected $signature = 'disposable:update {--write : Also overwrite the bundled copy (run locally, then commit)}';

    protected $description = 'Refresh the community list of disposable email domains refused at signup';

    public function handle(DisposableDomains $lists): int
    {
        $result = $lists->refresh();

        if (! $result['ok']) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        $list = $result['list'];

        if ($this->option('write')) {
            $header = "# Community list of disposable email domains, bundled fallback.\n"
                ."# Source: https://github.com/disposable-email-domains/disposable-email-domains (CC0)\n"
                ."# Refreshed daily into the cache by `php artisan disposable:update`; run it with --write\n"
                ."# locally to refresh this file. Our own additions live in ../disposable-domains.txt.\n";
            file_put_contents(resource_path(NotDisposableEmail::COMMUNITY_PATH), $header.$list);
            $this->line('Bundled copy updated.');
        }

        $this->info("Disposable domain list updated: {$result['count']} domains.");

        return self::SUCCESS;
    }
}
