<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use Throwable;

/**
 * Finds the URLs a mail client may open or load in an HTML body, the way a
 * browser would read them. A regex over the markup misses unquoted
 * attributes, srcset, meta refresh, CSS url() and hosts written with
 * backslashes or fullwidth characters; a real parser plus browser-style URL
 * normalization does not.
 *
 * Core (no Cloud dependency): the anti-phishing scanner (Cloud), the
 * broadcast preflight and the broadcast fan-out all read links through here.
 */
final class HtmlLinks
{
    /** Attributes whose whole value is one URL. */
    public const URL_ATTRIBUTES = [
        'href', 'src', 'action', 'formaction', 'background', 'poster', 'cite', 'data', 'xlink:href',
        'lowsrc', 'dynsrc', 'longdesc', 'icon', 'manifest', 'codebase', 'ping',
    ];

    /**
     * Deny by default: a URL position is a passive resource the client only
     * loads ONLY when it is one of the known pairs below (an image, a font
     * or stylesheet, a script, media, CSS url()). Everything else - links,
     * forms, meta refresh, <base>, frames, embeds, objects, unknown tags,
     * raw URLs - counts as something a reader can be sent to.
     */
    public static function isClickable(string $where, ?string $tag): bool
    {
        if ($where === 'css') {
            return false;
        }

        $passive = match ($where) {
            'src' => ['img', 'script', 'source', 'track', 'video', 'audio', 'input'],
            'srcset', 'imagesrcset' => ['img', 'source', 'link'],
            'lowsrc', 'dynsrc' => ['img'],
            'background' => ['body', 'table', 'tr', 'td', 'th'],
            'poster' => ['video'],
            'href' => ['link'],
            default => [],
        };

        return ! in_array($tag, $passive, true);
    }

    /** Attributes holding a list of "url [descriptor]" candidates. */
    public const SRCSET_ATTRIBUTES = ['srcset', 'imagesrcset'];

    /**
     * Every value in a URL position, as written (entities decoded, not yet
     * normalized). `where` names the position: an attribute name,
     * 'meta-refresh', 'css', or 'raw' (an absolute http(s) URL found anywhere
     * in the markup - comments and Outlook conditional blocks included).
     * `anchor` is the visible text of an <a>/<area> href. `tag` is the
     * element (lowercase) the value sits on, null for 'raw'.
     *
     * @return list<array{value: string, where: string, anchor: ?string, tag: ?string}>
     */
    public static function values(string $html, bool $raw = true, int $max = 500): array
    {
        $out = [];
        $tag = null;
        $push = function (string $value, string $where, ?string $anchor = null) use (&$out, $max, &$tag) {
            if (count($out) < $max && trim($value) !== '') {
                $out[] = ['value' => $value, 'where' => $where, 'anchor' => $anchor, 'tag' => $where === 'raw' ? null : $tag];
            }
        };

        if (trim($html) === '') {
            return [];
        }

        foreach (self::elements($html) as $el) {
            $tag = strtolower($el->nodeName);
            foreach ($el->attributes ?? [] as $attr) {
                $name = strtolower($attr->nodeName);
                $value = (string) $attr->nodeValue;

                if (in_array($name, self::URL_ATTRIBUTES, true)) {
                    $anchor = ($name === 'href' && in_array($tag, ['a', 'area'], true)) ? trim((string) $el->textContent) : null;
                    $push($value, $name, $anchor);
                } elseif (in_array($name, self::SRCSET_ATTRIBUTES, true)) {
                    foreach (self::srcset($value) as $u) {
                        $push($u, $name);
                    }
                } elseif ($name === 'style') {
                    foreach (self::cssUrls($value) as $u) {
                        $push($u, 'css');
                    }
                }
            }

            if ($tag === 'meta' && strtolower(trim((string) $el->getAttribute('http-equiv'))) === 'refresh') {
                if (($u = self::refreshUrl((string) $el->getAttribute('content'))) !== null) {
                    $push($u, 'meta-refresh');
                }
            }
            if ($tag === 'style') {
                foreach (self::cssUrls((string) $el->textContent) as $u) {
                    $push($u, 'css');
                }
            }
        }

        if ($raw) {
            foreach (self::bare(html_entity_decode($html, ENT_QUOTES | ENT_HTML5)) as $u) {
                $push($u, 'raw');
            }
        }

        return $out;
    }

    /**
     * Absolute http(s) URLs in plain text (what a mail client autolinks).
     *
     * @return list<string>
     */
    public static function bare(string $text): array
    {
        // Braces end a URL: "{{x|https://evil.example}}" (a merge-tag
        // fallback) must yield evil.example, not a host "evil.example}}".
        if ($text === '' || ! preg_match_all('#\bhttps?:[/\\\\]+[^\s<>"\'`{}]+#i', $text, $m)) {
            return [];
        }

        return array_map(fn ($u) => rtrim($u, '.,);:!?'), $m[0]);
    }

    /**
     * A URL as a browser resolves it, or null when it is not an http(s) or
     * protocol-relative URL (mailto:, cid:, #anchor, a relative path...).
     * Tabs/newlines removed, C0/space trimmed, backslashes read as slashes,
     * "https:evil.com" and "https:/evil.com" read as https://evil.com, the
     * host percent-decoded, lowercased, IDNA-mapped (UTS46: fullwidth letters
     * and ideographic dots fold to ASCII) and stripped of trailing dots.
     *
     * @return array{url: string, host: string, userinfo: bool}|null
     */
    public static function normalize(string $value): ?array
    {
        $v = (string) preg_replace('/[\t\n\r]+/', '', $value);
        $v = trim($v, "\x00..\x20");
        $v = str_replace('\\', '/', $v);
        if (str_starts_with($v, '//')) {
            $v = 'https:'.$v;
        }
        if (! preg_match('#^(https?):/*(.*)$#is', $v, $m)) {
            return null;
        }

        $scheme = strtolower($m[1]);
        $rest = $m[2];
        $authority = preg_split('#[/?\#]#', $rest, 2)[0] ?? '';

        $userinfo = false;
        if (($at = strrpos($authority, '@')) !== false) {
            $userinfo = true;
            $authority = substr($authority, $at + 1);
        }

        if (str_starts_with($authority, '[')) {
            $end = strpos($authority, ']');
            $host = $end === false ? $authority : substr($authority, 0, $end + 1);
        } else {
            $host = explode(':', $authority, 2)[0];
        }

        $host = self::host(rawurldecode($host));
        if ($host === '') {
            return null;
        }

        return ['url' => $scheme.'://'.$rest, 'host' => $host, 'userinfo' => $userinfo];
    }

    /** A hostname folded the way a browser does before DNS. */
    public static function host(string $host): string
    {
        $host = mb_strtolower(trim($host));
        if ($host !== '' && preg_match('/[^\x20-\x7e]/', $host)) {
            $ascii = function_exists('idn_to_ascii')
                ? idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46)
                : false;
            // Unmappable: keep it (still checked), with the dot variants folded.
            $host = $ascii ?: str_replace(["\u{3002}", "\u{FF0E}", "\u{FF61}"], '.', $host);
        }

        return rtrim($host, '.');
    }

    /** @return list<DOMElement> */
    private static function elements(string $html): array
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            // The XML prolog makes libxml read the markup as UTF-8.
            $doc->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        } catch (Throwable) {
            return [];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $out = [];
        foreach ($doc->getElementsByTagName('*') as $el) {
            $out[] = $el;
        }

        return $out;
    }

    /** @return list<string> */
    private static function srcset(string $value): array
    {
        $out = [];
        foreach (preg_split('/,(?=\s|[a-z\/\\\\])/i', $value) ?: [] as $candidate) {
            $url = preg_split('/\s+/', trim($candidate), 2)[0] ?? '';
            if ($url !== '') {
                $out[] = $url;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function cssUrls(string $css): array
    {
        $out = [];
        // CSS escapes (\2f) are rare in mail and decoded by no client we care
        // about consistently; url(), image-set strings and @import are what load.
        if (preg_match_all('#url\(\s*(["\']?)(.*?)\1\s*\)#is', $css, $m)) {
            array_push($out, ...$m[2]);
        }
        if (preg_match_all('#@import\s+(["\'])(.*?)\1#is', $css, $m)) {
            array_push($out, ...$m[2]);
        }

        return $out;
    }

    /** "5; url='https://x'" / "0;URL=https://x" / "0, https://x" -> the URL. */
    private static function refreshUrl(string $content): ?string
    {
        if (! preg_match('/^\s*[\d.]*\s*[;,]?\s*(?:url\s*=\s*)?(.*)$/is', $content, $m)) {
            return null;
        }
        $url = trim(trim($m[1]), '"\'');

        return $url === '' ? null : $url;
    }
}
