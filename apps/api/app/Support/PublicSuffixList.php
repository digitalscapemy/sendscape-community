<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * The Mozilla Public Suffix List (https://publicsuffix.org): every suffix
 * under which people register domains - "com", "com.my", "kawasaki.jp",
 * "*.ck" with its "!www.ck" exception, IDN TLDs - so we can tell a domain
 * someone owns ("syarikat.com.my") from a subdomain of one ("x.lovie.me").
 *
 * Only the ICANN section is used by default. The PRIVATE section lists
 * companies that hand out subdomains (duckdns.org, github.io, ...). Treating
 * those as suffixes would make "x.duckdns.org" a domain of its own - a free,
 * throwaway sending domain, which is exactly what abusers look for.
 *
 * Source: the copy cached by `psl:update` (monthly), else the bundled
 * resources/data/psl/public_suffix_list.dat. Matching follows the published
 * algorithm and is pinned by the official test vectors (PublicSuffixListTest).
 */
class PublicSuffixList
{
    public const CACHE_KEY = 'psl:list:v1';

    public const BUNDLED_PATH = 'data/psl/public_suffix_list.dat';

    private static ?self $current = null;

    /** @var array<string, true> */
    private array $icann = [];

    /** @var array<string, true> */
    private array $private = [];

    public static function current(): self
    {
        return self::$current ??= self::fromString(self::source());
    }

    /** Drop the per-process copy (after `psl:update`, and between tests). */
    public static function forget(): void
    {
        self::$current = null;
    }

    public static function source(): string
    {
        $cached = rescue(fn () => Cache::get(self::CACHE_KEY), null, false);

        if (is_string($cached) && self::looksValid($cached)) {
            return $cached;
        }

        return (string) file_get_contents(resource_path(self::BUNDLED_PATH));
    }

    /** Sanity check before a downloaded copy is trusted. */
    public static function looksValid(string $dat): bool
    {
        if (! str_contains($dat, '===BEGIN ICANN DOMAINS===') || ! str_contains($dat, '===BEGIN PRIVATE DOMAINS===')) {
            return false;
        }

        $list = self::fromString($dat);

        return $list->count() > 5000
            && $list->registrableDomain('x.syarikat.com.my') === 'syarikat.com.my'
            && $list->registrableDomain('x.example.co.uk') === 'example.co.uk';
    }

    public static function fromString(string $dat): self
    {
        $list = new self;
        $section = null;

        // Explicit newlines, not \R: like \s, it matches byte 0x85 inside
        // UTF-8 without /u and would cut IDN rules such as 公司.cn in half.
        foreach (preg_split("/\r\n|\n|\r/", $dat) as $line) {
            $line = trim($line);

            if (str_contains($line, '===BEGIN ICANN DOMAINS===')) {
                $section = 'icann';
            } elseif (str_contains($line, '===BEGIN PRIVATE DOMAINS===')) {
                $section = 'private';
            }

            if ($line === '' || str_starts_with($line, '//') || $section === null) {
                continue;
            }

            // A rule ends at the first space or tab. Not \s: without /u it
            // matches bytes 0x85/0xA0 inside UTF-8 and splits IDN rules (公司.cn).
            $rule = self::toAscii(preg_split('/[ \t]/', $line)[0]);

            if ($rule !== null) {
                $list->{$section}[$rule] = true;
            }
        }

        return $list;
    }

    public function count(): int
    {
        return count($this->icann) + count($this->private);
    }

    /**
     * The public suffix of $host ("com.my" for "a.b.com.my"), or null when
     * the host is not a usable name. Unlisted TLDs fall back to the implicit
     * "*" rule (the last label), as the algorithm prescribes.
     */
    public function publicSuffix(string $host, bool $icannOnly = true): ?string
    {
        $labels = $this->labels($host);

        if ($labels === null) {
            return null;
        }

        $n = count($labels);

        // Longest match first; an exception rule beats everything at its level.
        for ($i = 0; $i < $n; $i++) {
            $candidate = implode('.', array_slice($labels, $i));
            $parent = implode('.', array_slice($labels, $i + 1));

            if ($this->has('!'.$candidate, $icannOnly)) {
                return $parent;
            }

            if ($this->has($candidate, $icannOnly) || ($parent !== '' && $this->has('*.'.$parent, $icannOnly))) {
                return $candidate;
            }
        }

        return $labels[$n - 1];
    }

    /**
     * The domain someone registers: the public suffix plus one label
     * ("lovie.me" for "x.lovie.me", "syarikat.com.my" for itself). Null when
     * the host IS a public suffix ("com.my") or is not a usable name.
     * Always returned in ASCII (punycode) form.
     */
    public function registrableDomain(string $host, bool $icannOnly = true): ?string
    {
        $labels = $this->labels($host);
        $suffix = $labels === null ? null : $this->publicSuffix($host, $icannOnly);

        if ($suffix === null) {
            return null;
        }

        $suffixLabels = substr_count($suffix, '.') + 1;

        if (count($labels) <= $suffixLabels) {
            return null;
        }

        return implode('.', array_slice($labels, -($suffixLabels + 1)));
    }

    /** True when $host is itself a registrable domain, not a subdomain of one. */
    public function isRegistrableDomain(string $host, bool $icannOnly = true): bool
    {
        $root = $this->registrableDomain($host, $icannOnly);

        return $root !== null && $root === self::toAscii(strtolower(trim($host)));
    }

    private function has(string $rule, bool $icannOnly): bool
    {
        return isset($this->icann[$rule]) || (! $icannOnly && isset($this->private[$rule]));
    }

    /** @return list<string>|null */
    private function labels(string $host): ?array
    {
        $host = self::toAscii(strtolower(trim($host)));

        // Leading dot or empty labels ("a..b") make it not a host name.
        if ($host === null || $host === '' || str_starts_with($host, '.') || str_contains($host, '..')) {
            return null;
        }

        return explode('.', rtrim($host, '.'));
    }

    private static function toAscii(string $value): ?string
    {
        $value = mb_strtolower($value, 'UTF-8');

        if (preg_match('/^[\x20-\x7e]*$/', $value)) {
            return $value;
        }

        // Rules can carry "*." / "!" prefixes; convert only the name part.
        $prefix = '';

        if (preg_match('/^(\*\.|!)(.*)$/u', $value, $m)) {
            [$prefix, $value] = [$m[1], $m[2]];
        }

        $ascii = idn_to_ascii($value, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false ? null : $prefix.$ascii;
    }
}
