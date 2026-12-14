<?php

namespace App\Jobs;

use App\Contracts\QuotaPolicy;
use App\Contracts\SendGuard;
use App\Exceptions\RegionBusy;
use App\Exceptions\SendRejected;
use App\Mail\BroadcastFinished;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Contact;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\User;
use App\Services\PlatformMailer;
use App\Services\RegionThrottle;
use App\Services\SendCore;
use App\Services\SendPlane;
use App\Services\StagedSending;
use App\Services\SuppressionService;
use App\Support\HtmlLinks;
use App\Support\MergeTags;
use App\Support\OpenSendGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Send one chunk of a broadcast, then self-chain until no pending recipients
 * remain. Pacing = usleep between sends; the single queue worker serializes
 * broadcasts globally, keeping the SES send rate deterministic.
 *
 * Built to survive a server restart without the customer pressing anything:
 * - A recipient is marked `sending` just before its SES call and `sent`
 *   right after. A retried job sends only `pending` rows; a row it finds
 *   still `sending` was cut off mid-call by a killed worker, and SES may or
 *   may not have taken it, so it is failed as `interrupted` rather than sent
 *   twice.
 * - A chunk stops after marketing.chunk_seconds and chains the next one, so a
 *   worker told to stop (SIGTERM on deploy) finishes it inside the grace
 *   period instead of being killed mid-send.
 * - retryUntil + maxExceptions: a killed worker does not count towards
 *   failing the broadcast, only real exceptions do.
 * - One chain per broadcast: the chain token (cache) is replaced by restart(),
 *   and a job holding an older token exits, so broadcasts:reap restarting a
 *   broadcast whose old job is still queued never leaves two chains. A lock
 *   keeps two jobs of one broadcast from ever running at the same time.
 */
class SendBroadcastChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;

    /** Real exceptions before the job fails; a killed worker is not one. */
    public int $maxExceptions = 3;

    /**
     * The chain this job belongs to. Not constructor-promoted on purpose: jobs
     * queued before this property existed unserialize with it null, and a
     * promoted property would be uninitialized instead. Null = adopt: start a
     * new chain (legacy jobs, direct handle() calls).
     */
    public ?string $chain = null;

    public function __construct(public int $broadcastId, ?string $chain = null)
    {
        $this->chain = $chain;
    }

    /**
     * Start (or restart) the send chain of a broadcast. Any job still queued
     * for it from an earlier chain exits when it runs.
     */
    public static function restart(int $broadcastId): void
    {
        $chain = Str::random(20);
        Cache::forever(self::chainKey($broadcastId), $chain);
        static::dispatch($broadcastId, $chain);
    }

    public static function chainKey(int $broadcastId): string
    {
        return "broadcast-chain:{$broadcastId}";
    }

    public static function holderKey(int $broadcastId): string
    {
        return "broadcast-chunk-holder:{$broadcastId}";
    }

    /** Seconds before a job that found the lock taken tries again. */
    public const BUSY_RETRY_SECONDS = 5;

    /** Send plane: queue full enough / waiting for results / cell unreachable. */
    public const PLANE_BACKLOG_SECONDS = 2;

    public const PLANE_WAIT_SECONDS = 5;

    public const PLANE_RETRY_SECONDS = 30;

    /**
     * The lock is held by another job of this broadcast. When that job is of
     * the same chain it carries the chain on, so this one just exits. When it
     * is an OLDER chain (restart() ran while it was mid-chunk) its successor
     * will exit on the token check - dropping this job would end the
     * broadcast's only live chain, so it comes back in a few seconds instead.
     */
    protected function retryWhileBusy(): void
    {
        // Legacy/direct jobs adopt a chain only once they run.
        if ($this->chain === null) {
            return;
        }
        // Superseded, or the holder is this very chain: nothing to carry on.
        if (Cache::get(self::chainKey($this->broadcastId)) !== $this->chain
            || Cache::get(self::holderKey($this->broadcastId)) === $this->chain) {
            return;
        }
        // The sync queue ignores the delay and would recurse into the lock.
        if (config('queue.connections.'.($this->connection ?? config('queue.default')).'.driver') === 'sync') {
            return;
        }

        static::dispatch($this->broadcastId, $this->chain)
            ->delay(now()->addSeconds(self::BUSY_RETRY_SECONDS));
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(SendCore $core): void
    {
        // Longer than the job can run, so a worker killed while holding it
        // never blocks the retry (which comes after DB_QUEUE_RETRY_AFTER).
        $lock = Cache::lock("broadcast-chunk:{$this->broadcastId}", $this->timeout + 10);
        if (! $lock->get()) {
            $this->retryWhileBusy();

            return;
        }

        // Which chain holds the lock: a job that misses it (above) needs to
        // know whether the holder carries ITS chain on.
        $holderKey = self::holderKey($this->broadcastId);
        Cache::put($holderKey, (string) $this->chain, $this->timeout + 10);

        try {
            $next = $this->run($core);
        } finally {
            // Before dispatching: on a second worker (or the sync queue) the
            // next chunk must be able to take the lock.
            Cache::forget($holderKey);
            $lock->release();
        }

        if ($next !== null) {
            $job = static::dispatch($this->broadcastId, $this->chain);
            if ($next > 0) {
                $job->delay(now()->addSeconds($next));
            }
        }
    }

    /**
     * One chunk. Returns null when the chain ends here, otherwise the delay
     * in seconds before the next chunk (0 = at once).
     */
    protected function run(SendCore $core): ?int
    {
        $broadcast = Broadcast::with('domain')->find($this->broadcastId);
        if (! $broadcast || $broadcast->status !== 'sending' || ! $broadcast->domain) {
            return null;
        }

        $key = self::chainKey($this->broadcastId);
        if ($this->chain === null) {
            $this->chain = Str::random(20);
            Cache::forever($key, $this->chain);
            Cache::put(self::holderKey($this->broadcastId), $this->chain, $this->timeout + 10);
        } elseif (Cache::get($key) !== $this->chain) {
            // Superseded by restart(): the newer chain does the work.
            return null;
        }

        // A worker was killed between marking these and recording the
        // outcome. SES may have taken the message: never send it again.
        $broadcast->recipients()->where('status', 'sending')->update([
            'status' => 'failed', 'error' => 'interrupted',
        ]);

        // The domain was transferred to another account mid-send (superadmin
        // DomainManager::transfer()). Never send from a domain the sender no
        // longer owns - stop the whole broadcast like the kill-switch verdicts.
        if ($broadcast->domain->user_id !== $broadcast->user_id) {
            $broadcast->recipients()->where('status', 'pending')->update([
                'status' => 'skipped', 'error' => 'domain_not_owned',
            ]);
            $this->finalize($broadcast->fresh(), 'Sending stopped: the sending domain no longer belongs to this account.', forceFailed: true);

            return null;
        }

        $user = $broadcast->user;

        $staged = StagedSending::applies($broadcast);

        // The list itself is bad: stop before the next chunk makes it worse.
        // A staged broadcast is judged by its waves instead, until the last
        // wave is through - from then on this breaker guards the rest.
        $breakerOn = ! $staged || (int) $broadcast->stage >= count(StagedSending::boundaries());
        if ($breakerOn && $breach = $this->bounceBreach($broadcast)) {
            $broadcast->recipients()->where('status', 'pending')->update([
                'status' => 'skipped', 'error' => 'bounce_rate_too_high',
            ]);
            if ($user) {
                app(SuppressionService::class)->openReview($user, $breach['reason'], $breach['details']);
            }
            Log::warning('Broadcast stopped by the bounce breaker', ['broadcast' => $broadcast->id, 'user' => $broadcast->user_id] + $breach['details']);
            $this->finalize($broadcast->fresh(), "Sending stopped: {$breach['reason']} Clean the list before sending again.", forceFailed: true);

            return null;
        }

        $recipients = $broadcast->recipients()
            ->with('contact')
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit((int) config('marketing.chunk_size', 200))
            ->get();

        if ($recipients->isEmpty()) {
            // Send plane: messages handed over but without a result yet. The
            // broadcast is finished only once every one is known (or swept
            // as stuck by sendplane:sweep).
            if ($broadcast->recipients()->where('status', 'queued')->exists()) {
                $broadcast->touch();

                return self::PLANE_WAIT_SECONDS;
            }

            $this->finalize($broadcast);

            return null;
        }

        // Staged sending: at most what is left of the current wave, or wait
        // for the last wave's bounces, or pause on a bad list.
        if ($staged) {
            $stages = app(StagedSending::class);
            $gate = $stages->gate($broadcast);

            if ($gate['action'] === 'wait') {
                // touch(): broadcasts:reap must see this broadcast is alive.
                $broadcast->touch();

                return max(1, (int) $gate['delay']);
            }
            if ($gate['action'] === 'pause') {
                $stages->pause($broadcast, $gate['reason'], $gate['details']);

                return null;
            }
            if ($gate['limit'] < $recipients->count()) {
                $recipients = $recipients->take($gate['limit']);
            }
        }

        $delayMs = (int) config('marketing.send_delay_ms', 100);
        $quota = app(QuotaPolicy::class);
        $freeTier = $quota->brandsMarketingMail($user);
        $sendCap = $quota->marketingSendCap($user);
        $frontend = rtrim(config('app.frontend_url'), '/');
        $apiBase = rtrim(config('app.url'), '/');
        $deadline = microtime(true) + max(1, (int) config('marketing.chunk_seconds', 8));

        // Send plane (Superadmin > Regions: send path SQS + Lambda): the
        // recipient is handed to the region's queue instead of SES. Every rail
        // below runs exactly as for a direct send; pacing is RegionThrottle's
        // bulk slot, so no usleep.
        $plane = app(SendPlane::class);
        $region = (string) $broadcast->domain->region;
        $viaPlane = $plane->active($region);
        $template = null;
        $usedTags = [];
        if ($viaPlane) {
            $bulkRate = app(RegionThrottle::class)->limitsFor($region, RegionThrottle::BULK)['rate'];
            try {
                // Drip-feed: never more than a few seconds of work waiting in
                // the queue, so a pause or a tripped breaker stops quickly.
                if ($plane->backlog($region) >= $plane->backlogLimit($bulkRate)) {
                    $broadcast->touch();

                    return self::PLANE_BACKLOG_SECONDS;
                }
                $template = $plane->ensureTemplate($region, $broadcast->id, $core->broadcastTemplate($user, $broadcast->domain, $broadcast, $freeTier));
            } catch (\Throwable $e) {
                // The cell is unreachable: nothing was sent, try again shortly.
                Log::warning('Send plane unavailable; broadcast chunk retries', ['broadcast' => $broadcast->id, 'region' => $region, 'error' => $e->getMessage()]);
                $broadcast->touch();

                return self::PLANE_RETRY_SECONDS;
            }
            $usedTags = array_values(array_unique(array_merge(
                MergeTags::tags((string) $broadcast->html.' '.(string) $broadcast->subject),
                ['unsubscribe_url'],
            )));
            $delayMs = 0;
        }
        /** @var array<int, array{recipient: BroadcastRecipient, log: SendLog, reserved: ?string}> */
        $handed = [];

        try {
        foreach ($recipients as $recipient) {
            $contact = $recipient->contact;

            // Unsubscribed since the snapshot (or contact deleted) => skip.
            if (! $contact || ! $contact->isSubscribed()) {
                $recipient->update(['status' => 'skipped', 'error' => 'unsubscribed']);

                continue;
            }

            // Free-tier monthly send cap - one unit RESERVED per send (an
            // atomic conditional increment, so parallel broadcasts of one
            // account cannot overshoot it) and handed back below when the
            // send does not go out. A mid-broadcast cap hit stops cleanly
            // with the remainder skipped.
            $reservedKey = null;
            if ($sendCap !== null) {
                $reservedKey = QuotaCounter::reserveMarketingFor($user, $sendCap);
                if ($reservedKey === null) {
                    $broadcast->recipients()->where('status', 'pending')->update([
                        'status' => 'skipped', 'error' => 'free plan monthly send cap reached',
                    ]);
                    $this->finalize($broadcast->fresh(), 'Free plan monthly broadcast cap reached. Upgrade to continue.');

                    return null;
                }
            }
            $sent = false;

            $unsubscribeUrl = "{$frontend}/unsubscribe/{$contact->unsubscribe_token}";

            // Claimed before the SES call: see the class docblock. Through
            // the plane the claim is taken in bulk just before SQS gets the
            // messages (flushPlane) - nothing leaves before that.
            if (! $viaPlane) {
                $recipient->update(['status' => 'sending']);
            }

            try {
                // Merge tags per recipient ({{first_name|there}} ...) - pure,
                // and before the send, so a retry renders identically.
                $rendered = $broadcast->renderFor($contact, $unsubscribeUrl, $freeTier);

                // A link host the merge values brought in (never seen by the
                // template scan at BroadcastPreflight) is scanned before it
                // leaves. A refusal stops the whole broadcast: the same data
                // is very likely on more contacts.
                if ($refusal = $this->mergedLinkRefusal($broadcast, $user, $contact, $unsubscribeUrl, $rendered['html'])) {
                    $recipient->update(['status' => 'skipped', 'error' => $refusal->reason]);
                    $broadcast->recipients()->where('status', 'pending')->update([
                        'status' => 'skipped', 'error' => $refusal->reason,
                    ]);
                    Log::warning('Broadcast stopped: a merge-tag link was refused', ['broadcast' => $broadcast->id, 'user' => $broadcast->user_id, 'reason' => $refusal->reason]);
                    $this->finalize($broadcast->fresh(), "Sending stopped: {$refusal->getMessage()}", forceFailed: true);

                    return null;
                }

                $headers = [
                    'List-Unsubscribe' => "<{$apiBase}/api/unsubscribe/{$contact->unsubscribe_token}/one-click>",
                    'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                ];
                $payload = [
                    'from' => $broadcast->from_address,
                    'from_name' => $broadcast->from_name,
                    'to' => $recipient->email,
                    'subject' => $rendered['subject'],
                    'html' => $rendered['html'],
                    'reply_to' => $broadcast->reply_to,
                    'headers' => $headers,
                ];

                if ($viaPlane) {
                    $values = array_intersect_key(MergeTags::valuesFor($contact, $unsubscribeUrl), array_flip($usedTags));
                    $log = $core->queueBroadcast($user, $broadcast->domain, $payload, [
                        'tpl' => $template,
                        'values' => $values,
                        'headers' => array_map(fn ($n, $v) => ['Name' => $n, 'Value' => $v], array_keys($headers), $headers),
                    ], $plane);
                    $sent = true;

                    $handed[$log->id] = ['recipient' => $recipient, 'log' => $log, 'reserved' => $reservedKey];
                    if ($plane->buffered() >= (int) config('sendplane.flush_every', 50)) {
                        $this->flushPlane($plane, $handed, $user, $region);
                    }

                    if (microtime(true) >= $deadline) {
                        break;
                    }

                    continue;
                }

                $log = $core->sendBroadcast($user, $broadcast->domain, $payload, 'broadcast', yieldWhenBusy: true);
                $sent = true;

                $recipient->update(['status' => 'sent', 'send_log_id' => $log->id]);
            } catch (RegionBusy $e) {
                // The region is at its SES limit (superadmin > Regions). This
                // recipient goes back to pending (nothing reached SES); the
                // chain resumes once there is room. Not a failure - nothing is
                // logged against the send. touch(): proves to broadcasts:reap
                // a worker is still on it (a full 24h quota can hold a
                // broadcast for hours).
                $recipient->update(['status' => 'pending']);
                $broadcast->touch();

                return max(1, $e->retryAfter());
            } catch (SendRejected $e) {
                if (in_array($e->reason, ['account_paused', 'tenant_paused', 'sending_unavailable', 'domain_not_verified', 'domain_disabled', 'brand_verification_required'], true)) {
                    // The kill-switch class of verdicts applies to the whole
                    // broadcast - stop, mark it failed, skip the remainder.
                    $recipient->update(['status' => 'skipped', 'error' => $e->reason]);
                    $broadcast->recipients()->where('status', 'pending')->update([
                        'status' => 'skipped', 'error' => $e->reason,
                    ]);
                    $this->finalize($broadcast->fresh(), "Sending stopped: {$e->getMessage()}", forceFailed: true);

                    return null;
                }

                if ($e->reason === 'provider_error') {
                    // Provider refused this one message - a real failure,
                    // but not a reason to stop the rest of the list.
                    $recipient->update(['status' => 'failed', 'error' => $e->reason]);

                    continue;
                }

                // recipient_suppressed (or other per-recipient refusal): skip, continue.
                $recipient->update(['status' => 'skipped', 'error' => $e->reason]);
            } catch (\Throwable $e) {
                // Unexpected (not a SendRejected): the raw text is internal -
                // customers see the recipient error column, so keep it generic.
                $recipient->update(['status' => 'failed', 'error' => 'internal_error']);
                Log::warning('Broadcast recipient failed', ['broadcast' => $broadcast->id, 'error' => $e->getMessage()]);
            } finally {
                // Only a send SES took counts against the cap (also on the
                // return/continue paths above).
                if ($reservedKey !== null && ! $sent) {
                    QuotaCounter::releaseMarketingFor($user, $reservedKey);
                }
            }

            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }

            // Short jobs finish inside a restart's grace period; the rest of
            // this chunk is still pending and the next job takes it at once.
            if (microtime(true) >= $deadline) {
                break;
            }
        }
        } finally {
            // Every exit above (a kill-switch stop, a busy region, the end of
            // the chunk) hands over what is buffered first.
            if ($handed !== []) {
                $this->flushPlane($plane, $handed, $user, $region);
            }
        }

        return 0;
    }

    /**
     * Send the buffered plane messages to SQS. Taken = the recipient is
     * `queued` (its result decides sent/failed). Not taken = never sent:
     * the log row goes, the recipient is pending again, quota comes back.
     *
     * @param  array<int, array{recipient: BroadcastRecipient, log: SendLog, reserved: ?string}>  $handed
     */
    protected function flushPlane(SendPlane $plane, array &$handed, ?User $user, string $region): void
    {
        // Claim first, in one statement: `sending` + the log id, so a job
        // killed mid-flush leaves rows that are failed as interrupted (never
        // sent twice) and that a result can still find by log id.
        if ($handed !== []) {
            $cases = [];
            $bindings = [];
            foreach ($handed as $logId => $entry) {
                $cases[] = 'WHEN ? THEN CAST(? AS BIGINT)';
                array_push($bindings, $entry['recipient']->id, $logId);
            }
            $ids = array_map(fn ($e) => $e['recipient']->id, $handed);
            DB::update(
                'UPDATE broadcast_recipients SET status = ?, send_log_id = CASE id '.implode(' ', $cases).' END, updated_at = ? WHERE id IN ('.implode(',', array_fill(0, count($ids), '?')).')',
                array_merge(['sending'], $bindings, [now()], array_values($ids)),
            );
        }

        $outcome = $plane->flush();

        if ($outcome['sent'] !== []) {
            BroadcastRecipient::whereIn('send_log_id', $outcome['sent'])
                ->where('status', 'sending')
                ->update(['status' => 'queued', 'updated_at' => now()]);
        }

        foreach ($outcome['failed'] as $logId) {
            $entry = $handed[$logId] ?? null;
            if (! $entry) {
                continue;
            }
            app(SendCore::class)->unqueueBroadcast($entry['log'], $region);
            // A query, not $model->update(): the model never saw the bulk claim.
            BroadcastRecipient::whereKey($entry['recipient']->id)->update(['status' => 'pending', 'send_log_id' => null, 'updated_at' => now()]);
            if ($entry['reserved'] !== null && $user) {
                QuotaCounter::releaseMarketingFor($user, $entry['reserved']);
            }
        }

        $handed = [];
    }

    /** Link hosts already cleared for this broadcast (template + checked merge values). */
    protected ?array $clearedHosts = null;

    public static function linksKey(int $broadcastId): string
    {
        return "broadcast-links:{$broadcastId}";
    }

    /**
     * Run every link host in this recipient's rendered body that the template
     * did not already contain through the content guard, once per host per
     * broadcast. Null = clear to send.
     */
    protected function mergedLinkRefusal(Broadcast $broadcast, ?User $user, Contact $contact, string $unsubscribeUrl, string $html): ?SendRejected
    {
        $guard = app(SendGuard::class);
        if ($user === null || $guard instanceof OpenSendGuard) {
            return null;
        }

        // Cheap gate: only values of tags the template uses, and only one that
        // could form a URL (scheme colon, slash or backslash) or a bare domain
        // ("meta-verify.xyz/login" - clients autolink it, and as the whole
        // anchor text it is a claim the faked-anchor rule must see).
        $used = array_diff(MergeTags::tags((string) $broadcast->html), ['unsubscribe_url']);
        if ($used === []) {
            return null;
        }
        $values = MergeTags::valuesFor($contact, $unsubscribeUrl);
        $risky = false;
        $domainValues = [];
        foreach ($used as $tag) {
            $value = (string) ($values[$tag] ?? '');
            if ($value === '') {
                continue;
            }
            if (preg_match('#[:/\\\\]#', $value)) {
                $risky = true;
            }
            // An email address is neither a link nor an anchor claim.
            if (! str_contains($value, '@') && self::shownHost($value) !== '') {
                $risky = true;
                $domainValues[] = $value;
            }
        }
        if (! $risky) {
            return null;
        }

        // Keyed "host|shown": a host the template already links to is cleared
        // only with the anchor text the template gave it.
        if ($this->clearedHosts === null) {
            $this->clearedHosts = (array) Cache::get(self::linksKey($broadcast->id), []);
            foreach ([config('app.frontend_url'), config('app.url')] as $own) {
                if ($n = HtmlLinks::normalize((string) $own)) {
                    $this->clearedHosts[$n['host'].'|'] = true;
                }
            }
            foreach (HtmlLinks::values((string) $broadcast->html) as $v) {
                if ($n = HtmlLinks::normalize($v['value'])) {
                    $this->clearedHosts[$n['host'].'|'.self::shownHost($v['anchor'])] = true;
                }
            }
        }

        $candidates = HtmlLinks::values($html);
        foreach ($domainValues as $value) {
            $candidates[] = ['value' => preg_match('#^https?:#i', $value) ? $value : 'http://'.$value, 'where' => 'text', 'anchor' => null];
        }

        $new = [];
        foreach ($candidates as $v) {
            $n = HtmlLinks::normalize($v['value']);
            if (! $n) {
                continue;
            }
            $key = $n['host'].'|'.self::shownHost($v['anchor']);
            if (! isset($this->clearedHosts[$key]) && ! isset($new[$key])) {
                $new[$key] = ['url' => $n['url'], 'anchor' => $v['anchor']];
            }
        }
        if ($new === []) {
            return null;
        }

        $probe = implode('<br>', array_map(
            fn ($l) => '<a href="'.e($l['url']).'">'.e($l['anchor'] ?: $l['url']).'</a>',
            $new,
        ));

        try {
            $guard->assertSendable($user, (string) $broadcast->from_address, $broadcast->from_name, null, $probe, null, [
                'channel' => 'broadcast', 'broadcast_id' => $broadcast->id, 'source' => 'merge_tags',
            ]);
        } catch (SendRejected $e) {
            return $e;
        }

        foreach (array_keys($new) as $key) {
            $this->clearedHosts[$key] = true;
        }
        if (count($this->clearedHosts) <= 5000) {
            Cache::put(self::linksKey($broadcast->id), $this->clearedHosts, now()->addDays(2));
        }

        return null;
    }

    /**
     * The domain an anchor text claims, when the WHOLE text is a URL/domain
     * ("paypal.com/help") - the same reading as ContentScanner's
     * faked-anchor rule. '' when it is prose or empty.
     */
    protected static function shownHost(?string $anchor): string
    {
        $label = trim(html_entity_decode(strip_tags((string) $anchor), ENT_QUOTES | ENT_HTML5));
        if ($label !== '' && preg_match('#^(?:https?://)?((?:[a-z0-9-]+\.)+[a-z]{2,})(?:[/:?\#]\S*)?$#i', $label, $m)) {
            return strtolower($m[1]);
        }

        return '';
    }

    /**
     * The broadcast's own hard-bounce rate so far, when it is over the
     * breaker. Bounces arrive minutes after the send, so this undercounts -
     * the safe direction for a rule that stops a customer's send.
     *
     * @return array{reason: string, details: array<string, mixed>}|null
     */
    protected function bounceBreach(Broadcast $broadcast): ?array
    {
        $cfg = config('marketing.bounce_breaker', []);
        $minSent = (int) ($cfg['min_sent'] ?? 100);

        $sent = $broadcast->recipients()->where('status', 'sent')->count();
        if ($minSent <= 0 || $sent < $minSent) {
            return null;
        }

        $bounces = SendLog::query()
            ->whereIn('id', $broadcast->recipients()->whereNotNull('send_log_id')->select('send_log_id'))
            ->hardBounced()
            ->count();
        $rate = $bounces / $sent;

        if ($bounces < (int) ($cfg['min_bounces'] ?? 10) || $rate <= (float) ($cfg['rate'] ?? 0.08)) {
            return null;
        }

        return [
            'reason' => sprintf('Broadcast "%s" hard-bounce rate %.2f%% (%d of %d) is over the limit.', $broadcast->subject ?: (string) $broadcast->id, $rate * 100, $bounces, $sent),
            'details' => [
                'rule' => 'broadcast_bounce_rate',
                'broadcast_id' => $broadcast->id,
                'bounces' => $bounces, 'sent' => $sent,
                'rate' => round($rate * 100, 2), 'limit' => (float) ($cfg['rate'] ?? 0.08) * 100,
            ],
        ];
    }

    protected function finalize(Broadcast $broadcast, ?string $error = null, bool $forceFailed = false): void
    {
        $sent = $broadcast->recipients()->where('status', 'sent')->count();

        Cache::forget(self::chainKey($broadcast->id));
        Cache::forget(self::linksKey($broadcast->id));

        $broadcast->forceFill([
            'status' => ($forceFailed || $sent === 0) ? 'failed' : 'sent',
            'sent_count' => $sent,
            'failed_count' => $broadcast->recipients()->where('status', 'failed')->count(),
            'skipped_count' => $broadcast->recipients()->where('status', 'skipped')->count(),
            'error' => $error,
            'sent_at' => now(),
        ])->save();

        // A broadcast can run for a long time; the sender is rarely still
        // watching the page. Deduped on the broadcast id, so the retry paths
        // above cannot mail twice for one send.
        if ($broadcast->user) {
            app(PlatformMailer::class)->send(
                $broadcast->user,
                'broadcast.finished',
                new BroadcastFinished($broadcast, $sent, $broadcast->failed_count),
                'broadcast:'.$broadcast->id,
            );
        }
    }

    public function failed(?\Throwable $e): void
    {
        // A chain that was superseded never speaks for the broadcast.
        if ($this->chain !== null && Cache::get(self::chainKey($this->broadcastId)) !== $this->chain) {
            Log::warning('SendBroadcastChunk failed on a superseded chain', ['broadcast' => $this->broadcastId, 'error' => $e?->getMessage()]);

            return;
        }

        BroadcastRecipient::where('broadcast_id', $this->broadcastId)->where('status', 'sending')->update([
            'status' => 'failed', 'error' => 'interrupted',
        ]);
        Broadcast::whereKey($this->broadcastId)->where('status', 'sending')->update([
            'status' => 'failed',
            // Customer-visible; the exception text stays in the log below.
            'error' => 'Sending stopped unexpectedly. Contact support if it keeps happening.',
        ]);
        Log::error('SendBroadcastChunk failed', ['broadcast' => $this->broadcastId, 'error' => $e?->getMessage()]);
    }
}
