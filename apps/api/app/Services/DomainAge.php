<?php

namespace App\Services;

use App\Support\PublicSuffixList;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * When a domain was registered, from the registry's own RDAP server found
 * through IANA's bootstrap file (data.iana.org/rdap/dns.json). The shared
 * rdap.org relay answered 503 to production on 2026-11-11, so it is not used.
 * One signal for the risk watch: spam runs use domains bought days before.
 * Fail-open - a TLD without RDAP (.my, .be, .us ...) or a timeout gives no
 * signal. Cached per registrable domain: 30 days for an answer, 1 day for a
 * miss; the bootstrap file for 7 days.
 */
class DomainAge
{
    public const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';

    private const CACHE_PREFIX = 'domain-age:v2:';

    public function registeredAt(string $domain): ?Carbon
    {
        $root = PublicSuffixList::current()->registrableDomain($domain);

        if ($root === null) {
            return null;
        }

        $key = self::CACHE_PREFIX.$root;
        $cached = rescue(fn () => Cache::get($key), null, false);

        if (is_string($cached)) {
            return $cached === 'unknown' ? null : Carbon::parse($cached);
        }

        $at = $this->lookup($root);

        rescue(fn () => Cache::put($key, $at?->toIso8601String() ?? 'unknown', $at ? 86400 * 30 : 86400), null, false);

        return $at;
    }

    /** Age in whole days, or null when unknown. */
    public function ageInDays(string $domain): ?int
    {
        $at = $this->registeredAt($domain);

        return $at ? (int) $at->diffInDays(now()) : null;
    }

    protected function lookup(string $root): ?Carbon
    {
        $base = $this->serverFor($root);

        if ($base === null) {
            return null;
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get(rtrim($base, '/').'/domain/'.$root);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        foreach ((array) $response->json('events') as $event) {
            if (is_array($event) && ($event['eventAction'] ?? null) === 'registration' && is_string($event['eventDate'] ?? null)) {
                try {
                    return Carbon::parse($event['eventDate']);
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /** The registry RDAP base URL for $root's TLD, from IANA's bootstrap file. */
    protected function serverFor(string $root): ?string
    {
        $tld = substr((string) strrchr('.'.$root, '.'), 1);
        $map = rescue(fn () => Cache::remember('rdap:bootstrap:v1', 86400 * 7, function () {
            $response = Http::timeout(10)->acceptJson()->get(self::BOOTSTRAP_URL);
            if (! $response->successful()) {
                throw new \RuntimeException('RDAP bootstrap unavailable');
            }
            $map = [];
            foreach ((array) $response->json('services') as $service) {
                foreach ((array) ($service[0] ?? []) as $t) {
                    if (isset($service[1][0])) {
                        $map[mb_strtolower($t)] = $service[1][0];
                    }
                }
            }

            return $map;
        }), [], false);

        return $map[mb_strtolower($tld)] ?? null;
    }
}
