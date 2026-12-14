<?php

namespace App\Jobs;

use App\Mail\DomainRegionMoved;
use App\Models\Domain;
use App\Services\DomainManager;
use App\Services\PlatformMailer;
use App\Services\SecurityLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One domain of a bulk region move (Superadmin > Regions > Move domains).
 * Dispatched one per domain, spaced out, so SES identity calls stay under
 * their per-second limits and one failure never stops the rest. Progress is
 * counted in the cache under progressKey($from).
 */
class MoveDomainRegion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $domainId, public string $from, public string $to, public bool $notify) {}

    public static function progressKey(string $from): string
    {
        return "region-move:{$from}";
    }

    public function handle(DomainManager $domains): void
    {
        $domain = Domain::find($this->domainId);

        // Already moved (re-run) or removed meanwhile: nothing to do.
        if (! $domain || $domain->region !== $this->from) {
            $this->record('skipped');

            return;
        }

        try {
            $domain = $domains->moveRegion($domain, $this->to);
        } catch (\Throwable $e) {
            Log::warning('Bulk region move failed for a domain', ['domain' => $domain->domain, 'from' => $this->from, 'to' => $this->to, 'error' => $e->getMessage()]);
            $this->record('failed', $domain->domain.': '.$e->getMessage());

            return;
        }

        if ($domain->user) {
            app(SecurityLog::class)->record('admin.domain_region_moved', $domain->user, ['domain' => $domain->domain, 'from' => $this->from, 'to' => $this->to, 'bulk' => true]);

            if ($this->notify) {
                app(PlatformMailer::class)->send($domain->user, 'domain.region_moved', new DomainRegionMoved($domain, $this->from), "domain-moved:{$domain->id}:{$this->to}:bulk");
            }
        }

        $this->record('moved');
    }

    protected function record(string $outcome, ?string $error = null): void
    {
        $key = self::progressKey($this->from);

        Cache::lock($key.':lock', 10)->block(5, function () use ($key, $outcome, $error) {
            $p = Cache::get($key, []);
            $p[$outcome] = ($p[$outcome] ?? 0) + 1;
            if ($error) {
                $p['errors'] = array_slice(array_merge($p['errors'] ?? [], [$error]), -20);
            }
            Cache::put($key, $p, now()->addDay());
        });
    }
}
