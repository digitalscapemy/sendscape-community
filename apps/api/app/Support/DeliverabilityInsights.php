<?php

namespace App\Support;

use App\Models\Domain;
use App\Models\SendLog;
use App\Services\DnsLookup;
use Illuminate\Support\Facades\Cache;

/**
 * Deliverability insights per email (Resend's "Insights", 2026-12-05).
 *
 * Bodies are never stored, so the message-level facts (size, plain-text
 * part, link hosts) are captured as a small snapshot when the send is logged
 * (snapshot()); checks() then combines that with the sending domain's live
 * DNS (DMARC) and settings. Two groups, like Resend: "attention" checks are
 * fixes, "improvement" checks are recommendations.
 */
class DeliverabilityInsights
{
    /** Gmail clips a message body above this many bytes. */
    public const CLIP_BYTES = 102 * 1024;

    protected const MAX_HOSTS = 20;

    protected const NO_REPLY = ['noreply', 'no-reply', 'no_reply', 'donotreply', 'do-not-reply', 'do_not_reply'];

    /**
     * The message facts the checks need, or null when there is no HTML/text
     * body to judge (raw MIME).
     *
     * @param  array<string, mixed>  $payload
     * @return array{html_bytes: int, has_text: bool, link_hosts: list<string>, youtu_be: bool}|null
     */
    public static function snapshot(array $payload): ?array
    {
        if (isset($payload['raw'])) {
            return null;
        }

        $html = (string) ($payload['html'] ?? '');
        $text = (string) ($payload['text'] ?? '');
        if ($html === '' && $text === '') {
            return null;
        }

        $hosts = [];
        if ($html !== '' && preg_match_all('~href\s*=\s*["\']\s*https?://([^/"\'?#:\s]+)~i', $html, $m)) {
            foreach ($m[1] as $host) {
                $hosts[strtolower(rtrim($host, '.'))] = true;
                if (count($hosts) >= self::MAX_HOSTS) {
                    break;
                }
            }
        }

        return [
            'html_bytes' => strlen($html),
            'has_text' => trim($text) !== '',
            'link_hosts' => array_keys($hosts),
            'youtu_be' => isset($hosts['youtu.be']),
        ];
    }

    /**
     * @return array{available: bool, attention: list<array<string, mixed>>, improvements: list<array<string, mixed>>}
     */
    public static function checks(SendLog $log, ?Domain $domain): array
    {
        $snap = $log->insights;
        $fromHost = strtolower(substr(strrchr((string) $log->from_address, '@') ?: '', 1));
        $local = strtolower(strstr((string) $log->from_address, '@', true) ?: '');
        $root = PublicSuffixList::current()->registrableDomain($fromHost) ?? $fromHost;

        $attention = [];

        if (is_array($snap)) {
            $foreign = array_values(array_filter($snap['link_hosts'] ?? [], fn (string $h) => ! self::sameSite($h, $root, $domain)));
            $attention[] = self::check('link_domains', $foreign === [],
                'Links match the sending domain',
                $foreign === [] ? 'Every link points at '.$root.'.' : 'Links point at '.implode(', ', array_slice($foreign, 0, 5)).'. Links to a different domain than the sender look suspicious to spam filters.');
        }

        $dmarc = self::hasDmarc($fromHost, $root);
        $attention[] = self::check('dmarc', $dmarc,
            'DMARC record',
            $dmarc ? "A DMARC record is published for {$root}." : "No DMARC record found for {$root}. Gmail and Yahoo require one from bulk senders: add a TXT record at _dmarc.{$root}, for example v=DMARC1; p=none;");

        if (is_array($snap)) {
            $attention[] = self::check('plain_text', (bool) ($snap['has_text'] ?? false),
                'Plain-text version',
                ($snap['has_text'] ?? false) ? 'The message includes a plain-text part.' : 'Add a plain-text version: some clients and filters expect one next to the HTML.');
        }

        $noReply = in_array($local, self::NO_REPLY, true);
        $attention[] = self::check('no_reply', ! $noReply,
            'Not a no-reply address',
            $noReply ? "Sending from {$local}@ discourages replies, which inbox providers read as engagement. Use an address people can answer." : 'The sender accepts replies.');

        if (is_array($snap)) {
            $bytes = (int) ($snap['html_bytes'] ?? 0);
            $attention[] = self::check('body_size', $bytes < self::CLIP_BYTES,
                'Body size under 102 KB',
                $bytes < self::CLIP_BYTES ? sprintf('The HTML body is %s KB.', number_format($bytes / 1024, 1)) : sprintf('The HTML body is %s KB; Gmail clips messages over 102 KB and hides the rest, including the unsubscribe link.', number_format($bytes / 1024, 1)));

            $youtube = (bool) ($snap['youtu_be'] ?? false);
            $attention[] = self::check('youtube_links', ! $youtube,
                'Full YouTube links',
                $youtube ? 'Use youtube.com links instead of the youtu.be shortener, which spam filters treat like any URL shortener.' : 'No shortened YouTube links.');
        }

        $improvements = [];

        $isSub = $fromHost !== '' && $fromHost !== $root;
        $improvements[] = self::check('subdomain', $isSub,
            'Send from a subdomain',
            $isSub ? "Sending from {$fromHost} keeps this mail's reputation apart from {$root}." : "Use a subdomain per kind of mail (for example updates.{$root}) so marketing never affects the reputation of your transactional mail.");

        $tracking = $domain && ($domain->track_opens || $domain->track_clicks);
        $ownTracking = $domain && $domain->tracking_status === 'verified';
        $improvements[] = self::check('tracking_domain', ! $tracking || $ownTracking,
            'Custom tracking domain',
            ! $tracking ? 'Open and click tracking is off for this domain.' : ($ownTracking ? 'Tracked links use your own tracking domain.' : 'Tracked links use a shared domain. Set a custom tracking subdomain on the domain page so links carry your own name.'));

        return ['available' => is_array($snap), 'attention' => $attention, 'improvements' => $improvements];
    }

    protected static function check(string $key, bool $pass, string $title, string $detail): array
    {
        return ['key' => $key, 'pass' => $pass, 'title' => $title, 'detail' => $detail];
    }

    /** A link host on the sender's own site (or its tracking subdomain). */
    protected static function sameSite(string $host, string $root, ?Domain $domain): bool
    {
        if ($host === $root || str_ends_with($host, '.'.$root)) {
            return true;
        }
        if ($domain?->tracking_subdomain && $host === strtolower($domain->tracking_subdomain)) {
            return true;
        }

        return false;
    }

    /** _dmarc on the sending host, else on the organisational domain. Cached 10 minutes. */
    protected static function hasDmarc(string $host, string $root): bool
    {
        return Cache::remember('insights:dmarc:'.$host, 600, function () use ($host, $root) {
            $dns = app(DnsLookup::class);
            foreach (array_unique([$host, $root]) as $h) {
                if ($h === '') {
                    continue;
                }
                foreach ($dns->txt('_dmarc.'.$h) as $txt) {
                    if (stripos(trim($txt), 'v=DMARC1') === 0) {
                        return true;
                    }
                }
            }

            return false;
        });
    }
}
