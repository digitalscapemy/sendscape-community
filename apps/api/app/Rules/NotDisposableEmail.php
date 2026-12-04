<?php

namespace App\Rules;

use App\Models\Setting;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Cache;

/**
 * Rejects throwaway mailbox providers at signup.
 *
 * Two lists, both local files rather than a lookup against a third-party
 * API (registration must not depend on someone else's uptime):
 *  - OUR list, resources/data/disposable-domains.txt, edited by hand;
 *  - the COMMUNITY list (github.com/disposable-email-domains), bundled in
 *    resources/data/disposable/community.txt and refreshed daily into the
 *    cache by `disposable:update`. The cached copy wins over the bundled one.
 *
 * Matching walks up the labels, so a provider that hands out
 * {anything}.mailinator.com is caught by the one mailinator.com entry.
 */
class NotDisposableEmail implements ValidationRule
{
    public const CACHE_KEY = 'disposable:community:v1';

    public const OWN_PATH = 'data/disposable-domains.txt';

    public const COMMUNITY_PATH = 'data/disposable/community.txt';

    /** When the cached community copy was last downloaded (ISO 8601). */
    public const UPDATED_KEY = 'disposable:community:updated_at';

    /** Settings key for the operator's allow list. */
    public const ALLOW_KEY = 'disposable.allow';

    /** Mailbox providers real customers use. A list naming any of them is broken. */
    public const NEVER_DISPOSABLE = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com',
        'yahoo.com', 'icloud.com', 'me.com', 'proton.me', 'protonmail.com',
        'aol.com', 'gmx.com', 'gmx.de', 'yandex.com', 'mail.ru', 'zoho.com',
    ];

    /** Parsed once per process; `disposable:update` and tests call flush(). */
    private static ?array $domains = null;

    private static array $own = [];

    private static array $community = [];

    private static ?array $allowed = null;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $at = mb_strrpos($value, '@');

        // Not an address at all. The `email` rule owns that message; saying
        // anything here would just duplicate it.
        if ($at === false) {
            return;
        }

        $domain = mb_strtolower(trim(mb_substr($value, $at + 1)));

        if ($domain === '' || ! static::isDisposable($domain)) {
            return;
        }

        $fail('That email provider is not accepted. Please sign up with a permanent address.');
    }

    /** Convenience for callers holding a whole address (the OAuth path). */
    public static function isDisposableEmail(?string $email): bool
    {
        $at = mb_strrpos((string) $email, '@');

        if ($at === false) {
            return false;
        }

        return static::isDisposable(mb_strtolower(trim(mb_substr((string) $email, $at + 1))));
    }

    public static function isDisposable(string $domain): bool
    {
        return static::source($domain) !== null;
    }

    /**
     * Why $domain is refused: 'own' (our list), 'community', or null when it
     * is not (including when the operator allowed it). An allow entry beats
     * both lists, so a wrongly listed provider is one click to fix.
     */
    public static function source(string $domain): ?string
    {
        $domain = mb_strtolower(trim($domain));

        if ($domain === '' || static::allowedEntry($domain) !== null) {
            return null;
        }

        static::domains();

        foreach (static::candidates($domain) as $candidate) {
            if (isset(static::$own[$candidate])) {
                return 'own';
            }

            if (isset(static::$community[$candidate])) {
                return 'community';
            }
        }

        return null;
    }

    /** The allow entry covering $domain (itself or a parent), or null. */
    public static function allowedEntry(string $domain): ?string
    {
        $allowed = static::allowed();

        foreach (static::candidates(mb_strtolower(trim($domain))) as $candidate) {
            if (isset($allowed[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Operator exceptions, settings key `disposable.allow`: a JSON list of
     * {domain, reason, by, at}. Read once per process like the lists.
     *
     * @return array<string, array{domain: string, reason: ?string, by: ?string, at: ?string}>
     */
    public static function allowed(): array
    {
        if (static::$allowed !== null) {
            return static::$allowed;
        }

        $rows = json_decode((string) rescue(fn () => Setting::get(self::ALLOW_KEY), null, false), true);
        $out = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_string($row['domain'] ?? null)) {
                $out[$row['domain']] = $row + ['reason' => null, 'by' => null, 'at' => null];
            }
        }

        return static::$allowed = $out;
    }

    /** mail.sub.mailinator.com -> [mail.sub.mailinator.com, sub.mailinator.com, mailinator.com] */
    private static function candidates(string $domain): array
    {
        $labels = explode('.', $domain);
        $out = [];

        for ($i = 0; $i < count($labels) - 1; $i++) {
            $out[] = implode('.', array_slice($labels, $i));
        }

        return $out;
    }

    /** @return array<string, true> keyed for O(1) lookup */
    public static function domains(): array
    {
        if (static::$domains !== null) {
            return static::$domains;
        }

        $own = is_file($path = resource_path(self::OWN_PATH)) ? (string) file_get_contents($path) : '';

        static::$own = static::parse($own);
        static::$community = static::parse(static::communitySource());

        return static::$domains = static::$own + static::$community;
    }

    /** @return array<string, true> our hand-edited list */
    public static function ownDomains(): array
    {
        static::domains();

        return static::$own;
    }

    /** @return array<string, true> the community list (cached or bundled) */
    public static function communityDomains(): array
    {
        static::domains();

        return static::$community;
    }

    /** The cached community list when it is sane, else the bundled copy. */
    public static function communitySource(): string
    {
        $cached = rescue(fn () => Cache::get(self::CACHE_KEY), null, false);

        if (is_string($cached) && static::looksValid($cached)) {
            return $cached;
        }

        $path = resource_path(self::COMMUNITY_PATH);

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * Sanity check before a downloaded list is trusted: big enough to be the
     * real thing, and never naming a mainstream provider - a list that blocks
     * gmail.com would refuse half of all signups.
     */
    public static function looksValid(string $list): bool
    {
        $domains = static::parse($list);

        if (count($domains) < 1000 || ! isset($domains['mailinator.com'])) {
            return false;
        }

        foreach (self::NEVER_DISPOSABLE as $provider) {
            if (isset($domains[$provider])) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, true> */
    public static function parse(string $list): array
    {
        $domains = [];

        foreach (preg_split("/\r\n|\n|\r/", $list) as $line) {
            $line = mb_strtolower(trim($line));

            if ($line === '' || str_starts_with($line, '#') || ! preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/', $line)) {
                continue;
            }

            $domains[$line] = true;
        }

        return $domains;
    }

    /** Tests reconfigure the list between cases. */
    public static function flush(): void
    {
        static::$domains = null;
        static::$allowed = null;
    }
}
