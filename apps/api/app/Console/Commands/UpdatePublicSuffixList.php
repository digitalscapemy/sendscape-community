<?php

namespace App\Console\Commands;

use App\Support\PublicSuffixList;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Fetch the latest Public Suffix List into the cache, so new suffixes reach
 * production without a deploy. The bundled copy in resources/data/psl stays
 * the fallback; refresh it in the repo with --write now and then.
 *
 * A download that fails the sanity check is never stored - a broken list
 * would refuse (or wave through) every domain add.
 */
class UpdatePublicSuffixList extends Command
{
    protected $signature = 'psl:update {--write : Also overwrite the bundled copy (run locally, then commit)}';

    protected $description = 'Refresh the Public Suffix List used to tell domains from subdomains';

    public const URL = 'https://publicsuffix.org/list/public_suffix_list.dat';

    public function handle(): int
    {
        $response = rescue(fn () => Http::timeout(30)->get(self::URL), null, false);

        if (! $response || ! $response->successful()) {
            $this->error('Download failed'.($response ? " (HTTP {$response->status()})" : '').'; keeping the current list.');

            return self::FAILURE;
        }

        $dat = $response->body();

        if (! PublicSuffixList::looksValid($dat)) {
            $this->error('Downloaded list failed the sanity check; keeping the current list.');

            return self::FAILURE;
        }

        Cache::forever(PublicSuffixList::CACHE_KEY, $dat);
        PublicSuffixList::forget();

        if ($this->option('write')) {
            file_put_contents(resource_path(PublicSuffixList::BUNDLED_PATH), $dat);
            $this->line('Bundled copy updated.');
        }

        $this->info('Public Suffix List updated: '.PublicSuffixList::fromString($dat)->count().' rules.');

        return self::SUCCESS;
    }
}
