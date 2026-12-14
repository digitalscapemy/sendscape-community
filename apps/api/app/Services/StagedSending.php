<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\SendLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Staged broadcasts (2026-12-05, owner decision; replaces warm-up and
 * probation). A broadcast goes out in waves - 50, 100, 200, 1,000, 5,000,
 * then the rest (config/marketing.php 'staged') - and after each wave waits
 * for that mail's bounces before sending more. A dirty list stops after the
 * first 50 instead of hitting SES with the whole list.
 *
 * SendBroadcastChunk asks gate() before every chunk:
 *   send  - go on, at most `limit` more recipients in this wave
 *   wait  - the wave is out, its results are not in yet: come back later
 *   pause - the rates so far break a rule: the broadcast pauses (remaining
 *           recipients stay pending) until the customer resumes it
 *
 * Broadcasts from a fast-lane domain are not staged (owner rule).
 */
class StagedSending
{
    public static function applies(Broadcast $broadcast): bool
    {
        // Waiting between waves needs a real queue: on `sync` a delayed
        // dispatch runs at once and the wait would loop forever.
        return (bool) config('marketing.staged.enabled', true)
            && config('queue.default') !== 'sync'
            && $broadcast->user
            && ! $broadcast->domain?->fast_lane_at;
    }

    /** @return list<int> cumulative wave ends, e.g. [50, 150, 350, 1350, 6350] */
    public static function boundaries(): array
    {
        $total = 0;

        return array_map(function ($n) use (&$total) {
            return $total += (int) $n;
        }, array_values(config('marketing.staged.waves', [])));
    }

    /**
     * @return array{action: 'send', limit: int}|array{action: 'wait', delay: int}|array{action: 'pause', reason: string, details: array<string, mixed>}
     */
    public function gate(Broadcast $broadcast): array
    {
        $bounds = self::boundaries();
        $cfg = config('marketing.staged');

        while (true) {
            $stage = (int) $broadcast->stage;
            if ($stage >= count($bounds)) {
                return ['action' => 'send', 'limit' => PHP_INT_MAX];
            }

            $stats = $this->stats($broadcast);
            if ($stats['sent'] < $bounds[$stage]) {
                return ['action' => 'send', 'limit' => $bounds[$stage] - $stats['sent']];
            }

            // This wave is out: start (or continue) the wait for its results.
            if ($broadcast->stage_completed_at === null) {
                $broadcast->forceFill(['stage_completed_at' => now()])->save();

                return ['action' => 'wait', 'delay' => (int) $cfg['min_wait_seconds']];
            }

            $elapsed = (int) $broadcast->stage_completed_at->diffInSeconds(now(), true);
            if ($elapsed < (int) $cfg['min_wait_seconds']) {
                return ['action' => 'wait', 'delay' => max(1, (int) $cfg['min_wait_seconds'] - $elapsed)];
            }

            $settledEnough = $stats['sent'] > 0 && (float) $cfg['settled_ratio'] <= $stats['settled'] / $stats['sent'];
            if (! $settledEnough && $elapsed < (int) $cfg['max_wait_seconds']) {
                return ['action' => 'wait', 'delay' => (int) $cfg['poll_seconds']];
            }

            if ($breach = $this->breach($stats, $stage)) {
                return ['action' => 'pause'] + $breach;
            }

            // Clean: on to the next wave.
            $broadcast->forceFill(['stage' => $stage + 1, 'stage_completed_at' => null])->save();
        }
    }

    /**
     * Sent / settled / hard bounces / complaints among this broadcast's
     * recipients since the start or the last resume.
     *
     * @return array{sent: int, settled: int, bounces: int, complaints: int}
     */
    public function stats(Broadcast $broadcast): array
    {
        $logIds = BroadcastRecipient::query()
            ->where('broadcast_id', $broadcast->id)
            // `queued` = handed to the send plane, result not in yet: it is
            // out as far as the wave size is concerned.
            ->whereIn('status', ['sent', 'queued'])
            ->whereNotNull('send_log_id')
            ->select('send_log_id');

        $q = fn () => SendLog::query()->whereIn('id', $logIds)
            ->when($broadcast->staged_since, fn ($q) => $q->where('created_at', '>=', $broadcast->staged_since));

        return [
            'sent' => $q()->count(),
            'settled' => $q()->whereIn('status', ['delivered', 'bounced', 'complained'])->count(),
            'bounces' => $q()->hardBounced()->count(),
            'complaints' => $q()->where('status', 'complained')->count(),
        ];
    }

    /**
     * @param  array{sent: int, settled: int, bounces: int, complaints: int}  $s
     * @return array{reason: string, details: array<string, mixed>}|null
     */
    public function breach(array $s, int $stage): ?array
    {
        $cfg = config('marketing.staged');
        $rule = $cfg['rules'][$stage] ?? end($cfg['rules']);
        $sent = max(1, $s['sent']);
        $wave = $stage + 1;

        $details = ['rule' => 'broadcast_staged', 'wave' => $wave] + $s;

        $bounceRate = $s['bounces'] / $sent;
        if ($s['bounces'] >= (int) $rule['min_bounces'] && $bounceRate >= (float) $rule['bounce_rate']) {
            return [
                'reason' => sprintf('Hard-bounce rate %.1f%% (%d of %d) after wave %d.', $bounceRate * 100, $s['bounces'], $s['sent'], $wave),
                'details' => $details + ['rate' => round($bounceRate * 100, 2), 'limit' => (float) $rule['bounce_rate'] * 100],
            ];
        }

        $complaintRate = $s['complaints'] / $sent;
        if ($s['complaints'] >= (int) $cfg['min_complaints'] && $complaintRate > (float) $cfg['complaint_rate']) {
            return [
                'reason' => sprintf('Spam complaint rate %.2f%% (%d of %d) after wave %d.', $complaintRate * 100, $s['complaints'], $s['sent'], $wave),
                'details' => $details + ['rate' => round($complaintRate * 100, 2), 'limit' => (float) $cfg['complaint_rate'] * 100],
            ];
        }

        return null;
    }

    /** Pause the broadcast: remaining recipients stay pending for a resume. */
    public function pause(Broadcast $broadcast, string $reason, array $details): void
    {
        $broadcast->forceFill([
            'status' => 'paused',
            'error' => "Paused: {$reason} The addresses that bounced are already suppressed. Check where this list came from, then resume to send the rest.",
            'sent_count' => $broadcast->recipients()->where('status', 'sent')->count(),
            'failed_count' => $broadcast->recipients()->where('status', 'failed')->count(),
            'skipped_count' => $broadcast->recipients()->where('status', 'skipped')->count(),
        ])->save();

        Log::warning('Broadcast paused by staged sending', ['broadcast' => $broadcast->id, 'user' => $broadcast->user_id] + $details);

        // Tells the customer (account.review mail) and the operator (Slack,
        // superadmin Under review). Sending continues for everything else.
        if ($broadcast->user) {
            app(SuppressionService::class)->openReview($broadcast->user, "Broadcast \"{$broadcast->subject}\" paused: {$reason}", $details + ['broadcast_id' => $broadcast->id]);
        }
    }

    /**
     * Resume a paused broadcast: the waves start again from 50 on what is
     * left. Atomic on status = paused, so two clicks cannot start two send
     * chains. Returns false when it was not paused (or someone else won).
     */
    public function resume(Broadcast $broadcast): bool
    {
        $won = Broadcast::whereKey($broadcast->id)->where('status', 'paused')->update([
            'status' => 'sending',
            'error' => null,
            'stage' => 0,
            'stage_completed_at' => null,
            'staged_since' => now(),
            'resume_count' => DB::raw('resume_count + 1'),
            'updated_at' => now(),
        ]);

        return $won === 1;
    }

    /** Whether the customer may still resume this broadcast themselves. */
    public static function canResume(Broadcast $broadcast): bool
    {
        return (int) $broadcast->resume_count < (int) config('marketing.staged.max_resumes', 2);
    }

    /** The broadcast page's view, or null when the broadcast is not staged. */
    public static function present(Broadcast $broadcast): ?array
    {
        if (! in_array($broadcast->status, ['sending', 'paused'], true) || ! $broadcast->user || ! self::applies($broadcast)) {
            return null;
        }

        $waves = count(config('marketing.staged.waves', []));

        return [
            'wave' => min((int) $broadcast->stage + 1, $waves + 1),
            'waves' => $waves + 1,
            'waiting' => $broadcast->status === 'sending' && $broadcast->stage_completed_at !== null,
            'waiting_since' => $broadcast->stage_completed_at?->toIso8601String(),
            'can_resume' => self::canResume($broadcast),
        ];
    }
}
