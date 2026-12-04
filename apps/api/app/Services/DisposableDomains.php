<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Rules\NotDisposableEmail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Operator side of the throwaway-provider lists (NotDisposableEmail holds the
 * matching): refresh the community list, report its state, and keep the allow
 * list of providers that are on a list by mistake. Used by
 * `disposable:update` and superadmin > Users > Email domains.
 */
class DisposableDomains
{
    public const URL = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf';

    /**
     * Download and cache the community list. Never stores a list that fails
     * the sanity check - a broken one could refuse real customers.
     *
     * @return array{ok: bool, count?: int, error?: string, list?: string}
     */
    public function refresh(): array
    {
        $response = rescue(fn () => Http::timeout(30)->get(self::URL), null, false);

        if (! $response || ! $response->successful()) {
            return ['ok' => false, 'error' => 'Download failed'.($response ? " (HTTP {$response->status()})" : '').'; the current list was kept.'];
        }

        $list = $response->body();

        if (! NotDisposableEmail::looksValid($list)) {
            return ['ok' => false, 'error' => 'The downloaded list failed the safety check; the current list was kept.'];
        }

        Cache::forever(NotDisposableEmail::CACHE_KEY, $list);
        Cache::forever(NotDisposableEmail::UPDATED_KEY, now()->toIso8601String());
        NotDisposableEmail::flush();

        return ['ok' => true, 'count' => count(NotDisposableEmail::parse($list)), 'list' => $list];
    }

    public function status(): array
    {
        NotDisposableEmail::flush();
        $cached = rescue(fn () => Cache::get(NotDisposableEmail::CACHE_KEY), null, false);
        $fromCache = is_string($cached) && NotDisposableEmail::looksValid($cached);

        $own = count(NotDisposableEmail::parse((string) @file_get_contents(resource_path(NotDisposableEmail::OWN_PATH))));
        $community = count(NotDisposableEmail::parse(NotDisposableEmail::communitySource()));

        return [
            'total' => count(NotDisposableEmail::domains()),
            'community' => $community,
            'own' => $own,
            'source' => $fromCache ? 'downloaded' : 'bundled',
            'updated_at' => $fromCache ? rescue(fn () => Cache::get(NotDisposableEmail::UPDATED_KEY), null, false) : null,
            'allowed' => array_values(NotDisposableEmail::allowed()),
        ];
    }

    /** What happens to a signup on $domain, and why. */
    public function check(string $domain): array
    {
        $domain = DomainBlocklist::normalize($domain);
        $ban = app(DomainBlocklist::class)->match($domain, DomainBlocklist::KIND_EMAIL);
        NotDisposableEmail::flush();

        return [
            'domain' => $domain,
            'banned' => $ban ? ['domain' => $ban->domain, 'reason' => $ban->reason] : null,
            'disposable' => NotDisposableEmail::source($domain),
            'allowed' => NotDisposableEmail::allowedEntry($domain),
            'blocked' => $ban !== null || NotDisposableEmail::source($domain) !== null,
        ];
    }

    public function allow(string $domain, ?string $reason, User $by): void
    {
        $rows = NotDisposableEmail::allowed();
        $rows[$domain] = ['domain' => $domain, 'reason' => $reason, 'by' => $by->name, 'at' => now()->toIso8601String()];

        $this->save($rows);
    }

    public function disallow(string $domain): bool
    {
        $rows = NotDisposableEmail::allowed();

        if (! isset($rows[$domain])) {
            return false;
        }

        unset($rows[$domain]);
        $this->save($rows);

        return true;
    }

    private function save(array $rows): void
    {
        Setting::set(NotDisposableEmail::ALLOW_KEY, $rows ? json_encode(array_values($rows)) : null);
        NotDisposableEmail::flush();
    }
}
