<?php

namespace App\Support;

use App\Exceptions\SendRejected;
use App\Exceptions\UnsafeUrl;
use App\Services\SendCore;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Turns `attachments[].path` (a public https URL, Resend's field name) into
 * the base64 `content` SendCore already understands.
 *
 * Sendscape stores no files: the bytes are fetched once, held in memory for
 * this one send, and dropped. Every hop is SSRF-checked and pinned
 * (OutboundUrl), redirects are followed by hand so each Location is checked
 * too, and the body goes into a CappedSink so a huge or endless response is
 * aborted by curl itself at the per-message attachment budget.
 *
 * 🔒 Never add Guzzle's `stream => true` here: it routes the request to the
 * PHP StreamHandler, which ignores CURLOPT_RESOLVE (DNS rebinding reopens)
 * and whose timeout does not bound reading the body.
 *
 * Called from SendCore::send() AFTER the kill switch, domain and suppression
 * rails, so a paused or unverified account never makes us fetch anything,
 * and a fetch refusal is logged as a rejected row like every other rail.
 */
final class AttachmentFetcher
{
    public const MAX_REDIRECTS = 3;

    public const TIMEOUT_SECONDS = 15;

    /** Wall clock for ALL downloads of one message, redirects included. */
    public const TOTAL_SECONDS = 30;

    public const CONNECT_TIMEOUT_SECONDS = 5;

    /** Fetches per account per minute - a cap on using us as a download proxy. */
    public const PER_MINUTE = 60;

    /**
     * @param  list<array<string, mixed>>  $attachments  validated EmailPayload attachments
     * @return list<array<string, mixed>> the same list, every `path` replaced by `content`
     *
     * @throws SendRejected
     */
    public function resolve(array $attachments, int|string $accountKey): array
    {
        $budget = SendCore::MAX_ATTACHMENT_TOTAL_BYTES;
        $deadline = microtime(true) + self::TOTAL_SECONDS;

        // Inline content counts against the same budget first.
        foreach ($attachments as $a) {
            if (! empty($a['content'])) {
                $budget -= (int) floor(strlen((string) $a['content']) * 3 / 4);
            }
        }

        foreach ($attachments as $i => $a) {
            if (empty($a['path'])) {
                continue;
            }

            if (! RateLimiter::attempt('attachment-fetch:'.$accountKey, self::PER_MINUTE, fn () => true, 60)) {
                throw SendRejected::attachmentFetchRateLimited();
            }

            $filename = (string) $a['filename'];
            [$bytes, $type] = $this->fetch((string) $a['path'], $filename, max(0, $budget), $deadline);
            $budget -= strlen($bytes);

            unset($a['path']);
            $a['content'] = base64_encode($bytes);
            if (empty($a['content_type']) && $type !== null) {
                $a['content_type'] = $type;
            }
            $attachments[$i] = $a;
        }

        return $attachments;
    }

    /**
     * One URL, same guard, budget and per-account rate limit as resolve().
     * Used by the MCP upload tools (ChatGPT's file download_url, or a public
     * image to re-host).
     *
     * @return array{0: string, 1: ?string} bytes and the response media type
     *
     * @throws SendRejected
     */
    public function download(string $url, string $filename, int|string $accountKey): array
    {
        if (! RateLimiter::attempt('attachment-fetch:'.$accountKey, self::PER_MINUTE, fn () => true, 60)) {
            throw SendRejected::attachmentFetchRateLimited();
        }

        return $this->fetch($url, $filename, SendCore::MAX_ATTACHMENT_TOTAL_BYTES, microtime(true) + self::TOTAL_SECONDS);
    }

    /**
     * @return array{0: string, 1: ?string} bytes and the response media type
     *
     * @throws SendRejected
     */
    private function fetch(string $url, string $filename, int $budget, float $deadline): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $remaining = $deadline - microtime(true);
            if ($remaining < 1) {
                throw SendRejected::attachmentFetchFailed($filename, 'downloading the attachments took too long.');
            }

            try {
                $addresses = OutboundUrl::assertSafe($url, 'Attachment URLs');
            } catch (UnsafeUrl $e) {
                throw SendRejected::attachmentFetchFailed($filename, $e->getMessage());
            }

            $sink = new CappedSink($budget);

            try {
                $response = Http::timeout(min(self::TIMEOUT_SECONDS, (int) floor($remaining)))
                    ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                    ->withoutRedirecting()
                    ->withOptions(OutboundUrl::pinned($url, $addresses))
                    ->withUserAgent('Sendscape-Attachments/1.0')
                    ->sink($sink)
                    ->get($url);
            } catch (Throwable) {
                if ($sink->exceeded) {
                    throw SendRejected::attachmentsTooLarge(SendCore::MAX_ATTACHMENT_TOTAL_BYTES);
                }

                throw SendRejected::attachmentFetchFailed($filename, 'the server did not answer in time.');
            }

            $status = $response->status();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = trim((string) $response->header('Location'));
                if ($location === '' || ($url = $this->absolute($url, $location)) === null) {
                    throw SendRejected::attachmentFetchFailed($filename, 'the server sent an invalid redirect.');
                }

                continue;
            }

            if ($status < 200 || $status >= 300) {
                throw SendRejected::attachmentFetchFailed($filename, "the server answered HTTP {$status}.");
            }

            $length = $response->header('Content-Length');
            if ($length !== '' && is_numeric($length) && (int) $length > $budget) {
                throw SendRejected::attachmentsTooLarge(SendCore::MAX_ATTACHMENT_TOTAL_BYTES);
            }

            // The sink is the real cap; this re-check also covers fakes and
            // any handler that ignores the write return value.
            $bytes = $response->body();
            if ($sink->exceeded || strlen($bytes) > $budget) {
                throw SendRejected::attachmentsTooLarge(SendCore::MAX_ATTACHMENT_TOTAL_BYTES);
            }

            if ($bytes === '') {
                throw SendRejected::attachmentFetchFailed($filename, 'the file is empty.');
            }

            return [$bytes, $this->mediaType((string) $response->header('Content-Type'))];
        }

        throw SendRejected::attachmentFetchFailed($filename, 'too many redirects.');
    }

    private function absolute(string $base, string $location): ?string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        if (! str_starts_with($location, '/') || str_starts_with($location, '//')) {
            return null;
        }

        $p = parse_url($base);

        return strtolower($p['scheme']).'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '').$location;
    }

    private function mediaType(string $header): ?string
    {
        $type = strtolower(trim(explode(';', $header)[0]));

        return preg_match('#^[\w.+-]+/[\w.+-]+$#', $type) && strlen($type) <= 78
            && $type !== 'application/octet-stream' ? $type : null;
    }
}
