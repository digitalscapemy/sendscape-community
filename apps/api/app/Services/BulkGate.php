<?php

namespace App\Services;

use App\Models\DeferredSend;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\SendStream;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Bulk guard for the transactional doors (config/bulk.php). A blast - one
 * subject to many people in a few minutes, or a lot of mail from one account
 * whatever the subject - from an account that is neither fast lane nor
 * proven goes out in the broadcast waves (config marketing.staged): the rest
 * of the blast is ACCEPTED as `queued` and released wave by wave, each wave
 * waiting for the bounces of the one before. A wave that breaks a rule holds
 * the stream and opens a review; an operator releases or cancels it in
 * superadmin > Bulk sends. Queued mail nobody acts on expires after
 * SendCore::DEFER_MAX_HOURS with its quota refunded, like any queued send.
 *
 * One-off mail (codes, receipts, resets) never reaches a threshold, and
 * mail that does not match a held stream's subject is not held with it.
 *
 * Detection counts recipients in two cache buckets of half the window each,
 * so the window is between half and the full bulk.window_minutes - only for
 * accounts the gate applies to, so proven senders pay nothing per send.
 * sends:bulk-watch does the same from send_logs every minute for everyone,
 * which is how proven and fast-lane blasts are seen (Phase 1, alert only).
 */
class BulkGate
{
    /** SendCore::defer() verdict for a send this gate parked. */
    public const VERDICT = 'bulk_staged';

    public function __construct(protected StagedSending $stages) {}

    /**
     * Decide for a send that is about to go. Null = send it now; otherwise
     * park it: ['stream' => id, 'delay' => seconds before it asks again].
     *
     * @return array{stream: int, delay: int}|null
     */
    public function admit(User $user, string $channel, ?string $subject, int $units, ?Domain $domain = null): ?array
    {
        if (! $this->applies($user, $channel, $domain)) {
            return null;
        }

        $units = max(1, $units);
        $fingerprint = self::fingerprint($subject);
        $stream = $this->activeStream($user, $fingerprint) ?? $this->detect($user, $fingerprint, $subject, $units);
        if (! $stream) {
            return null;
        }

        $this->touch($stream);
        $delay = $this->gate($stream, $units);

        return $delay === null ? null : ['stream' => $stream->id, 'delay' => $delay];
    }

    /** A parked send asks again. Null = send it now, otherwise seconds to wait. */
    public function release(int $streamId, int $units): ?int
    {
        $stream = SendStream::find($streamId);
        if (! $stream || ! in_array($stream->status, ['staged', 'held'], true)) {
            return null;
        }

        // Parked mail asking again keeps its stream alive: sends:bulk-watch
        // ends streams idle for bulk.idle_minutes, and an ended stream would
        // let the rest of the blast out without its waves.
        $this->touch($stream);

        return $this->gate($stream, max(1, $units));
    }

    /**
     * A send this gate let go did not leave (its region is full): its place
     * in the wave comes back, so waiting mail never counts as sent. A wave
     * marked complete because of it is open again.
     */
    public function giveBack(int $streamId, int $units): void
    {
        $units = max(1, $units);
        $undone = SendStream::whereKey($streamId)->where('status', 'staged')->where('sent', '>=', $units)
            ->decrement('sent', $units);
        if (! $undone) {
            return;
        }

        $stream = SendStream::find($streamId);
        $bound = $stream ? (StagedSending::boundaries()[$stream->stage] ?? null) : null;
        if ($bound !== null) {
            SendStream::whereKey($streamId)->where('stage', $stream->stage)->where('sent', '<', $bound)
                ->update(['stage_completed_at' => null]);
        }
    }

    /**
     * admit() said go, but the send is parked for its region instead: give
     * its place back and name its stream, so the replay asks the gate again.
     *
     * @return array{stream: int}|null  null = not part of a blast
     */
    public function reparked(User $user, string $channel, ?string $subject, int $units, ?Domain $domain = null): ?array
    {
        if (! $this->applies($user, $channel, $domain)) {
            return null;
        }

        $stream = $this->activeStream($user, self::fingerprint($subject));
        if (! $stream) {
            return null;
        }
        $this->giveBack($stream->id, $units);

        return ['stream' => $stream->id];
    }

    /** Whether sends of this account through this door are staged at all. */
    public function applies(User $user, string $channel, ?Domain $domain = null): bool
    {
        return (bool) config('bulk.enabled', true)
            && in_array($channel, (array) config('bulk.channels', []), true)
            && ! $this->exempt($user, $domain);
    }

    /** A fast-lane domain (reviewed trust) or a proven account: watched, never staged. */
    public function exempt(User $user, ?Domain $domain = null): bool
    {
        return $domain?->fast_lane_at !== null || $this->proven($user);
    }

    public function proven(User $user): bool
    {
        return Cache::remember("bulk:proven:{$user->id}", 3600, function () use ($user) {
            $cfg = config('bulk.proven');
            $q = fn () => SendLog::where('user_id', $user->id)->notSandbox()->sent();
            $sent = $q()->count();
            if ($sent < (int) $cfg['min_sent']) {
                return false;
            }

            return $q()->hardBounced()->count() / $sent <= (float) $cfg['max_bounce_rate']
                && $q()->where('status', 'complained')->count() / $sent <= (float) $cfg['max_complaint_rate'];
        });
    }

    /** sha1 of the subject with digits and spacing normalised ("Your code 123456" = "Your code 987654"). */
    public static function fingerprint(?string $subject): string
    {
        $s = mb_strtolower(trim((string) $subject));
        $s = preg_replace('/\d+/u', '#', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;

        return sha1($s);
    }

    /** The Subject header of a raw MIME message (SMTP), for the fingerprint. */
    public static function subjectOf(array $payload): ?string
    {
        if (isset($payload['subject'])) {
            return (string) $payload['subject'];
        }
        if (! isset($payload['raw'])) {
            return null;
        }

        $head = preg_split("/\r?\n\r?\n/", (string) $payload['raw'], 2)[0] ?? '';
        // Unfold continuation lines before matching.
        $head = preg_replace("/\r?\n[ \t]+/", ' ', $head) ?? $head;

        return preg_match('/^Subject:[ \t]*(.*)$/mi', $head, $m) ? iconv_mime_decode(trim($m[1]), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : null;
    }

    public function activeStream(User $user, ?string $fingerprint): ?SendStream
    {
        return SendStream::where('user_id', $user->id)
            ->whereIn('status', ['staged', 'passed', 'held'])
            ->where('last_seen_at', '>=', now()->subMinutes((int) config('bulk.idle_minutes', 30)))
            ->orderBy('id')
            ->get()
            ->first(fn (SendStream $s) => $s->matches($fingerprint));
    }

    /**
     * Open a stream. Its waves pick up from what already went out: the
     * first wave boundary at or below $sent is treated as just finished, so
     * the next step is waiting for the bounces of what was sent before the
     * blast was noticed.
     */
    public function open(User $user, ?string $fingerprint, ?string $subject, int $sent, string $status): ?SendStream
    {
        // Two sends crossing the threshold together open one stream.
        if (! Cache::add('bulk:open:'.$user->id.':'.($fingerprint ?? '*'), 1, 60)) {
            return SendStream::where('user_id', $user->id)->whereIn('status', SendStream::ACTIVE)
                ->latest('id')->get()->first(fn (SendStream $s) => $s->matches($fingerprint));
        }

        $stage = 0;
        foreach (StagedSending::boundaries() as $i => $bound) {
            if ($sent >= $bound) {
                $stage = $i;
            }
        }

        $stream = SendStream::create([
            'user_id' => $user->id,
            'fingerprint' => $fingerprint,
            'subject_sample' => $subject !== null ? mb_substr($subject, 0, 200) : null,
            'status' => $status,
            'stage' => $stage,
            'sent' => $sent,
            'started_at' => now()->subMinutes((int) config('bulk.window_minutes', 10)),
            'last_seen_at' => now(),
        ]);

        $context = [
            'stream' => $stream->id,
            'user' => $user->id,
            'scope' => $fingerprint === null ? 'account' : 'subject',
            'subject' => $stream->subject_sample,
            'recipients' => $sent,
            'staged' => $status === 'staged',
        ];
        Log::warning('Bulk send detected through the transactional doors', $context);
        app(SecurityLog::class)->record('send.bulk_detected', $user, $context);

        return $stream;
    }

    /** Cancel a stream's queued sends (superadmin). Returns how many. */
    public function cancelQueued(SendStream $stream): int
    {
        $cancelled = 0;
        DeferredSend::where('user_id', $stream->user_id)->orderBy('id')->each(function (DeferredSend $d) use ($stream, &$cancelled) {
            if ((int) ($d->payload['bulk_stream'] ?? 0) === $stream->id) {
                app(SendCore::class)->cancelDeferred($d, 'bulk_cancelled: This bulk send was stopped by Sendscape support. Your quota was refunded.');
                $cancelled++;
            }
        });

        return $cancelled;
    }

    protected function detect(User $user, string $fingerprint, ?string $subject, int $units): ?SendStream
    {
        $window = max(2, (int) config('bulk.window_minutes', 10)) * 60;
        $half = intdiv($window, 2);
        $bucket = intdiv(time(), $half);

        $count = function (string $scope) use ($user, $bucket, $units, $window) {
            $key = "bulk:c:{$user->id}:{$scope}:";
            Cache::add($key.$bucket, 0, $window);

            return (int) Cache::increment($key.$bucket, $units) + (int) Cache::get($key.($bucket - 1), 0);
        };

        $bySubject = $count($fingerprint);
        $byAccount = $count('*');

        // The send that crosses the line is not out yet: the stream counts
        // what went before it, and the gate decides for this one.
        if ($bySubject >= (int) config('bulk.subject_threshold', 200)) {
            return $this->open($user, $fingerprint, $subject, $bySubject - $units, 'staged');
        }
        if ($byAccount >= (int) config('bulk.account_threshold', 1000)) {
            return $this->open($user, null, null, $byAccount - $units, 'staged');
        }

        return null;
    }

    /** Null = this send may go now; otherwise seconds to wait. */
    protected function gate(SendStream $stream, int $units): ?int
    {
        $bounds = StagedSending::boundaries();
        $cfg = config('marketing.staged');

        for ($guard = 0; $guard <= count($bounds) + 1; $guard++) {
            if ($stream->status === 'held') {
                return (int) config('bulk.held_retry_seconds', 300);
            }
            if ($stream->status !== 'staged') {
                return null;
            }

            $stage = $stream->stage;
            if ($stage >= count($bounds)) {
                $stream->forceFill(['status' => 'passed'])->save();

                return null;
            }

            if ($stream->sent < $bounds[$stage]) {
                // Atomic: concurrent sends cannot overfill a wave.
                $won = SendStream::whereKey($stream->id)->where('status', 'staged')
                    ->where('stage', $stage)->where('sent', '<', $bounds[$stage])
                    ->increment('sent', $units);
                if ($won) {
                    $stream->sent += $units;

                    return null;
                }
                $stream->refresh();

                continue;
            }

            // This wave is out: wait for its results.
            if ($stream->stage_completed_at === null) {
                $stream->forceFill(['stage_completed_at' => now()])->save();

                return (int) $cfg['min_wait_seconds'];
            }

            $elapsed = (int) $stream->stage_completed_at->diffInSeconds(now(), true);
            if ($elapsed < (int) $cfg['min_wait_seconds']) {
                return max(1, (int) $cfg['min_wait_seconds'] - $elapsed);
            }

            $stats = $this->stats($stream);
            $settled = $stats['sent'] > 0 && (float) $cfg['settled_ratio'] <= $stats['settled'] / $stats['sent'];
            if (! $settled && $elapsed < (int) $cfg['max_wait_seconds']) {
                return (int) $cfg['poll_seconds'];
            }

            if ($breach = $this->stages->breach($stats, $stage)) {
                $this->hold($stream, $breach);

                return (int) config('bulk.held_retry_seconds', 300);
            }

            // Clean: on to the next wave (once, even with sends racing).
            SendStream::whereKey($stream->id)->where('stage', $stage)
                ->update(['stage' => $stage + 1, 'stage_completed_at' => null, 'updated_at' => now()]);
            $stream->refresh();
        }

        return (int) $cfg['poll_seconds'];
    }

    /**
     * The account's real sends through the gated doors since the stream
     * started - including what went out before it was noticed.
     *
     * @return array{sent: int, settled: int, bounces: int, complaints: int}
     */
    protected function stats(SendStream $stream): array
    {
        $q = fn () => SendLog::where('user_id', $stream->user_id)
            ->where('created_at', '>=', $stream->started_at)
            ->whereIn('channel', (array) config('bulk.channels', []))
            ->sent();

        return [
            'sent' => $q()->count(),
            'settled' => $q()->whereIn('status', ['delivered', 'bounced', 'complained'])->count(),
            'bounces' => $q()->hardBounced()->count(),
            'complaints' => $q()->where('status', 'complained')->count(),
        ];
    }

    /** @param  array{reason: string, details: array<string, mixed>}  $breach */
    protected function hold(SendStream $stream, array $breach): void
    {
        $won = SendStream::whereKey($stream->id)->where('status', 'staged')->update([
            'status' => 'held',
            'reason' => mb_substr($breach['reason'], 0, 255),
            'details' => json_encode($breach['details']),
            'updated_at' => now(),
        ]);
        $stream->refresh();
        if (! $won || ! $stream->user) {
            return;
        }

        $details = ['rule' => 'bulk_staged', 'stream_id' => $stream->id] + $breach['details'];
        $what = $stream->subject_sample ? "Bulk send \"{$stream->subject_sample}\"" : 'Bulk sending';
        Log::warning('Bulk send held by its waves', ['stream' => $stream->id, 'user' => $stream->user_id] + $breach['details']);
        app(SecurityLog::class)->record('send.bulk_held', $stream->user, $details);
        // Customer mail + superadmin Under review. Their other mail still goes.
        app(SuppressionService::class)->openReview($stream->user, "{$what} held: {$breach['reason']}", $details);
    }

    protected function touch(SendStream $stream): void
    {
        if ($stream->last_seen_at === null || $stream->last_seen_at->lt(now()->subMinute())) {
            $stream->forceFill(['last_seen_at' => now()])->save();
        }
    }
}
