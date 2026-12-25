<?php

namespace App\Services;

use App\Contracts\QuotaPolicy;
use App\Contracts\SendGuard;
use App\Contracts\SendPacing;
use App\Exceptions\RegionBusy;
use App\Exceptions\SendRejected;
use App\Jobs\DeliverDeferredSend;
use App\Mail\Transport\Capability;
use App\Mail\Transport\MailTransport;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\DeferredSend;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Support\AttachmentFetcher;
use App\Support\Brand;
use App\Support\BroadcastHtml;
use App\Support\DeliverabilityInsights;
use App\Support\SesRegions;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The single send pipeline. Both the HTTP API and the Node SMTP daemon funnel
 * through here, so every safety rail (kill switch, domain verification,
 * suppression, quota) is enforced in exactly one place.
 */
class SendCore
{
    /**
     * What a customer sees for a provider-side failure: the send log's error
     * column is public (dashboard, GET /v1/emails, the email.failed webhook),
     * so it carries OUR wording only. The provider's raw exception text names
     * endpoints, regions and on access errors even account ARNs - it goes to
     * the server log and nowhere else.
     */
    public const PROVIDER_ERROR_LOG = 'provider_error: The mail provider could not send this message.';

    public const TENANT_PAUSED_LOG = 'tenant_paused: Sending was paused for reputation reasons.';

    public const TENANT_PAUSED_REASON = 'Sending was paused automatically for reputation reasons. Contact support.';

    public const SENDING_UNAVAILABLE_LOG = 'sending_unavailable: Sending from this region is temporarily unavailable.';

    /**
     * Hard cap on recipients per message. Bounce/complaint risk to the shared
     * SES account scales with recipients, so a single call can't fan out
     * without bound (the per-message quota only counts messages).
     */
    public const MAX_RECIPIENTS_PER_MESSAGE = 50;

    public const MAX_ATTACHMENTS_PER_MESSAGE = 10;

    /** Decoded bytes, all attachments together (~13.5 MB on the wire as base64). */
    public const MAX_ATTACHMENT_TOTAL_BYTES = 10 * 1024 * 1024;

    /**
     * Header names a customer may never set: the ones that address, identify
     * or structure the message. A customer-set Bcc: would fan out past the
     * suppression rail exactly like the raw-MIME hole sendRaw() closed.
     * List-Unsubscribe itself is allowed (transactional mail may carry the
     * customer's own link); List-Unsubscribe-Post is the RFC 8058 one-click
     * contract broadcasts own. x-ses-* is reserved by SES itself.
     */
    public const PROTECTED_HEADERS = [
        'from', 'to', 'cc', 'bcc', 'subject', 'reply-to', 'sender', 'return-path', 'date',
        'message-id', 'mime-version', 'content-type', 'content-transfer-encoding',
        'content-disposition', 'content-id', 'list-unsubscribe-post',
        'dkim-signature', 'received', 'authentication-results',
    ];

    public const TAG_PATTERN = '/^[A-Za-z0-9_-]{1,256}$/';

    /**
     * Sandbox recipients (delivered@ / bounced@ / complained@ / suppressed@,
     * optionally +label) exercise the whole pipeline - rails, log row,
     * webhooks - without SES, quota, or a suppression write. The onboarding
     * sender is accepted ONLY for sandbox-only messages, so a brand-new
     * account can complete the quickstart before verifying a domain.
     *
     * Domain and sender come from config/brand.php: Brand::sandboxDomain()
     * and Brand::sandboxFrom().
     */

    /** The configured MailTransport driver; SesClient on Sendscape Cloud. */
    public function __construct(protected MailTransport $ses) {}

    /**
     * @param  array{
     *     from: string, from_name?: string,
     *     to: string|array<int, string>, cc?: string|array<int, string>, bcc?: string|array<int, string>,
     *     subject?: string, html?: string, text?: string,
     *     reply_to?: string|array<int, string>,
     *     headers?: array<string, string>,
     *     attachments?: list<array{filename: string, content: string, content_type?: ?string, content_id?: ?string, disposition?: ?string}>,
     *     tags?: list<array{name: string, value: string}>|array<string, string>,
     *     raw?: string
     * }  $payload  attachments[].content is base64; it is decoded here and never logged.
     *
     * @throws SendRejected
     */
    public function send(User $user, array $payload, string $channel = 'api'): SendLog
    {
        // Parse the addresses up front (pure string work) so a rejection at
        // any rail below can still be logged with from/to attribution.
        // For raw MIME the DKIM-signed identity is the message's own From:
        // header, which may differ from the envelope from. Validate THAT so a
        // raw send can't spoof a domain this user hasn't verified.
        // The bare address drives every rail and the log row; the display name
        // (from "Name <addr>" or the SMTP daemon's from_name) only ever
        // decorates the From: header handed to SES.
        $fromName = null;
        if (isset($payload['raw'])) {
            $from = $this->rawMessageFrom($payload['raw']);
        } else {
            // Strict: one mailbox, or '' (refused below as invalid_from). The
            // lenient parseAddress let 'ceo@victim.com,me@mine.com' through
            // as one string whose last '@' resolved to mine.com.
            [$from, $parsedName] = self::parseSender((string) ($payload['from'] ?? ''));
            $fromName = trim((string) ($payload['from_name'] ?? '')) ?: $parsedName;
        }

        // Three lists for SES, ONE merged list for the rails: the recipient
        // cap and the suppression check must see every address a message can
        // reach, or cc/bcc would be a way around them. [0] is still the first
        // To, which is what to_address and the dashboard search key on.
        $to = $this->addressList($payload['to'] ?? []);
        $cc = $this->addressList($payload['cc'] ?? []);
        $bcc = $this->addressList($payload['bcc'] ?? []);
        $recipients = array_values(array_merge($to, $cc, $bcc));

        // Normalised copies written back, so logSend reads one shape whatever
        // front door (API, SMTP daemon, raw) built the payload.
        $payload['to'] = $to;
        $payload['cc'] = $cc;
        $payload['bcc'] = $bcc;
        $payload['reply_to'] = $this->addressList($payload['reply_to'] ?? []);
        $payload['tags'] = $this->normalizeTags($payload['tags'] ?? []);

        // Decoded bytes live only in this local; the base64 leaves the payload
        // right here so nothing downstream (logSend included) can ever store
        // attachment content.
        $rawAttachments = (array) ($payload['attachments'] ?? []);
        unset($payload['attachments']);
        $attachments = [];

        // Any sandbox address in the mix makes this a sandbox row, rejected
        // or not - the dashboard must never show test traffic as real.
        if (array_filter($recipients, fn (string $a) => self::isSandboxAddress($a))) {
            $channel = 'sandbox';
        }
        $sandbox = null;

        $domain = null;

        // Every refusal is logged as a 'rejected' row (then rethrown) so
        // customers and operators can see WHY sends failed in the dashboard -
        // rails used to reject invisibly, which made the 2026-07-27 incident
        // needlessly hard to diagnose.
        try {
            // 1. Kill switch.
            if (! $user->isActive()) {
                throw SendRejected::paused();
            }

            if (count($recipients) > self::MAX_RECIPIENTS_PER_MESSAGE) {
                throw SendRejected::tooManyRecipients(self::MAX_RECIPIENTS_PER_MESSAGE);
            }

            // Several mailboxes, a comma/semicolon list or a malformed
            // address: refused before any rail reads the sender. (Raw MIME
            // keeps failing closed at domain resolution, as before.)
            if ($from === '' && ! isset($payload['raw'])) {
                throw self::invalidFrom();
            }

            // Customer headers, tags and attachments are validated inside the
            // try on purpose: a refusal here is logged like every other rail's.
            $payload['headers'] = $this->sanitizeHeaders($payload['headers'] ?? []);
            $this->assertTags($payload['tags']);

            // Content and sender checks (SendGuard; Cloud: anti-phishing). A
            // hit throws. Before the sandbox split on
            // purpose: the rails can be exercised against sandbox addresses
            // without anything reaching SES.
            if (isset($payload['raw'])) {
                app(SendGuard::class)->assertRawSendable($user, $from, $payload['raw'], ['channel' => $channel]);
            } else {
                app(SendGuard::class)->assertSendable($user, $from, $fromName, $payload['subject'] ?? null, $payload['html'] ?? null, $payload['text'] ?? null, ['channel' => $channel]);
            }

            // Sandbox: all-or-nothing (mixed real + sandbox is refused, so a
            // half-message can never go out), and only the four known
            // mailboxes exist under the reserved domain.
            $sandbox = $this->classifySandbox($recipients);

            // 2. Sending domain must be verified + enabled for this user. The
            //    onboarding sender needs none - but only when every recipient
            //    is sandbox, i.e. when nothing can actually leave.
            $domain = ($sandbox !== null && strcasecmp($from, Brand::sandboxFrom()) === 0)
                ? null
                : $this->resolveVerifiedDomain($user, $from);

            // 3. Suppression check over every recipient (one message, any
            //    suppressed address refuses it). Runs for sandbox too: a REAL
            //    suppression of a sandbox address still counts.
            foreach ($recipients as $rcpt) {
                if (Suppression::isSuppressedFor($user, $rcpt)) {
                    throw SendRejected::suppressed($rcpt);
                }
            }
            if ($sandbox === 'suppressed') {
                // The real verdict a client should learn to handle - without
                // a suppressions row being written.
                throw SendRejected::suppressed($this->firstSandboxAddress($recipients, 'suppressed'));
            }

            // Attachments decode AFTER the kill switch, domain and
            // suppression rails: an attachments[].path is an outbound fetch,
            // and a paused, unverified or suppressed send must never make us
            // download anything. A fetch refusal is logged like any rail's.
            if (array_filter($rawAttachments, fn ($a) => is_array($a) && ! empty($a['upload_id']))) {
                $rawAttachments = $this->resolveUploads(array_values($rawAttachments), $user);
            }
            if (array_filter($rawAttachments, fn ($a) => is_array($a) && ! empty($a['path']))) {
                $rawAttachments = app(AttachmentFetcher::class)->resolve(array_values($rawAttachments), $user->id);
            }
            [$attachments, $payload['attachments_meta']] = $this->decodeAttachments($rawAttachments);

            // 4. Quota: reserve the send atomically (increment-then-check under a
            //    row lock) so a concurrent burst can't all pass on a stale read.
            //    The daily burst cap is the primary abuse rail.
            //    Effective limits include an active promo voucher boost, if any.
            //    One unit per RECIPIENT (to + cc + bcc), as SES meters it.
            //    Sandbox sends never reach SES and cost nothing.
            if ($sandbox === null) {
                // The customer's own cap first (Mailgun's custom sending
                // limit), then the plan quota.
                app(CustomSendingLimit::class)->check($user, count($recipients));

                QuotaCounter::reserve($user, $user->effectiveDailyLimit(), $user->effectiveMonthlyLimit(), count($recipients));
            }
        } catch (SendRejected $e) {
            $this->logSend($user, $domain, null, $from, $recipients, $payload, $channel, 'rejected', "{$e->reason}: {$e->getMessage()}");

            // Outside QuotaCounter::reserve()'s locked transaction on purpose:
            // it holds a row lock on the user, and this is the hottest path in
            // the product. A no-op for every non-quota rejection.
            app(QuotaAlerts::class)->afterRejection($user, $e);

            throw $e;
        }

        if ($sandbox !== null) {
            return $this->completeSandbox($user, $domain, $from, $payload, $recipients, $sandbox);
        }

        // 5. Hand to SES. The provider call is built once as plain data so a
        //    message parked by the region throttle replays byte-for-byte.
        $call = isset($payload['raw'])
            ? ['kind' => 'raw', 'raw' => $payload['raw'], 'recipients' => $recipients]
            : [
                'kind' => 'email',
                'from' => $this->friendlyFrom($from, $fromName),
                'to' => $to,
                'subject' => $payload['subject'] ?? '(no subject)',
                'html' => self::providerHtml($payload['html'] ?? null),
                'text' => $payload['text'] ?? null,
                'options' => [
                    'cc' => $cc,
                    'bcc' => $bcc,
                    'reply_to' => $payload['reply_to'],
                    'headers' => $payload['headers'],
                    'attachments' => $attachments,
                    'tags' => $this->tagsAsList($payload['tags']),
                ],
            ];

        // 5--. Bulk guard (config/bulk.php): a blast through this door from
        //     an account that is neither fast lane nor proven goes out in
        //     waves - accepted now as `queued`, released wave by wave.
        $bulk = app(BulkGate::class)->admit($user, $channel, BulkGate::subjectOf($payload), count($recipients), $domain);
        if ($bulk !== null) {
            $log = $this->defer($user, $domain, $from, $recipients, $payload, $channel, $call, RegionThrottle::TRANSACTIONAL, true, BulkGate::VERDICT, $bulk);
            app(QuotaAlerts::class)->afterSend($user);

            return $log;
        }

        // 5-. Fast lane (per domain, App\Services\FastLane): accept now and
        //    let the dedicated `fastlane` workers hand it to SES, so the
        //    caller never waits on the provider round-trip. Paced as BULK,
        //    so the region's transactional reserve still protects everyone
        //    else's password resets and receipts. No new-account pacing.
        if ($domain->fast_lane_at !== null) {
            $log = $this->defer($user, $domain, $from, $recipients, $payload, $channel, $call, RegionThrottle::BULK, true, self::FAST_LANE);
            app(QuotaAlerts::class)->afterSend($user);

            return $log;
        }

        // 5a. Region pacing (superadmin > Regions). Over the SES rate we
        //     wait a moment; still full (or the 24h quota is) = the message
        //     is ACCEPTED as `queued` and delivered as soon as there is
        //     room. Never a refusal - the owner's rule.
        $busy = $this->acquireSlot($user, $domain->region, count($recipients), RegionThrottle::TRANSACTIONAL, self::THROTTLE_WAIT_MS);
        if ($busy !== null) {
            $bulk = app(BulkGate::class)->reparked($user, $channel, BulkGate::subjectOf($payload), count($recipients), $domain);
            $log = $this->defer($user, $domain, $from, $recipients, $payload, $channel, $call, RegionThrottle::TRANSACTIONAL, true, $busy, $bulk);
            app(QuotaAlerts::class)->afterSend($user);

            return $log;
        }

        try {
            $messageId = $this->deliver($user, $domain, $call, $from, $recipients, $payload, $channel, true, null);
        } catch (RegionBusy $e) {
            $bulk = app(BulkGate::class)->reparked($user, $channel, BulkGate::subjectOf($payload), count($recipients), $domain);
            $log = $this->defer($user, $domain, $from, $recipients, $payload, $channel, $call, RegionThrottle::TRANSACTIONAL, true, $e->verdict, $bulk);
            app(QuotaAlerts::class)->afterSend($user);

            return $log;
        }

        // 6. Log.
        $log = $this->logSend($user, $domain, $messageId, $from, $recipients, $payload, $channel, 'accepted');

        // 7. Warn once when this send pushes the account past 80% of its
        //    monthly limit. Deduped per billing period by PlatformMailer.
        app(QuotaAlerts::class)->afterSend($user);

        return $log;
    }

    /** defer() verdict for a fast-lane send: no wait, its own queue. */
    public const FAST_LANE = 'fast_lane';

    /** The queue the fast-lane workers listen on (deploy/services.md). */
    public const FAST_LANE_QUEUE = 'fastlane';

    /**
     * How long a fast-lane worker may block for a per-second slot before
     * releasing the job. Must stay below the fastlane worker's --timeout (60s):
     * waiting in-process keeps a backlog out of the jobs table (no release loop).
     */
    public const FAST_LANE_WAIT_MS = 25_000;

    /** How long a send may block for a per-second slot before it is queued instead. */
    public const THROTTLE_WAIT_MS = 2000;

    /** A queued message that still finds no room after this long is failed (quota refunded). */
    public const DEFER_MAX_HOURS = 26;

    public const DEFER_EXPIRED_LOG = 'provider_busy: The message could not be sent in time and was not delivered. Your quota was refunded.';

    protected function throttle(): RegionThrottle
    {
        return app(RegionThrottle::class);
    }

    /**
     * Room for this send under both the new-account pacing and the region's
     * SES limits. Null = go ahead; otherwise the verdict the caller parks on.
     */
    /** $pace = false: a fast-lane domain's send, exempt from new-account pacing. */
    protected function acquireSlot(User $user, ?string $region, int $units, string $class, int $waitMs, bool $pace = true): ?string
    {
        $pacing = app(SendPacing::class);
        if ($pace && ! $pacing->attempt($user, $units)) {
            return SendPacing::HOURLY;
        }

        $busy = $this->throttle()->acquire($region, $units, $class, $waitMs);
        if ($busy !== null && $pace) {
            $pacing->release($user, $units);
        }

        return $busy;
    }

    /**
     * The one SES hand-off for every path (send, sendBroadcast, a deferred
     * replay): tenant + configuration set resolved NOW, the provider call
     * made, and on failure the outcome recorded (a new row, or the queued
     * row updated) and rethrown as SendRejected - exactly the verdicts
     * send() always produced.
     *
     * @param  array<string, mixed>  $call  From send()/sendBroadcast(); see performCall().
     *
     * Except SES's 24-hour quota: nothing is wrong with the message, so
     * nothing is recorded or refunded and the caller parks it (RegionBusy).
     *
     * @throws SendRejected
     * @throws RegionBusy
     */
    protected function deliver(User $user, Domain $domain, array $call, string $from, array $recipients, array $payload, string $channel, bool $quotaReserved, ?SendLog $queued): string
    {
        // Sends carry the customer's tenant only when BOTH the tenant and
        // this identity's association are confirmed in SES - a
        // half-configured tenant must never break sending.
        // Drivers without tenants / configuration sets (SMTP) skip both.
        $ses = $this->ses->forRegion($domain->region);
        $tenantName = $ses->supports(Capability::TENANTS) ? $this->tenantFor($user, $domain) : null;
        $setOptions = $ses->supports(Capability::CONFIGURATION_SETS) ? $this->sesOptions($user, $domain, $tenantName) : [];

        try {
            return $this->sendWithConfigSet($domain, $setOptions, fn (array $set) => $this->performCall($ses, $call, $tenantName, $set));
        } catch (\Throwable $e) {
            if (self::isDailyQuotaExceeded($e)) {
                $this->throttle()->release($domain->region, count($recipients));
                app(SendPacing::class)->release($user, count($recipients));
                $this->holdRegion($domain->region);

                throw new RegionBusy((string) $domain->region, RegionThrottle::DAILY);
            }

            // The reservation was taken before the send; hand it back so a
            // provider failure doesn't permanently consume the customer's quota.
            if ($quotaReserved) {
                // A parked message reserved on the day it was ACCEPTED: hand
                // the units back to that day/month bucket, not today's.
                QuotaCounter::release($user, count($recipients), $queued?->created_at);
            }
            $this->throttle()->release($domain->region, count($recipients));
            app(SendPacing::class)->release($user, count($recipients));

            if ($e instanceof AwsException && $e->getAwsErrorCode() === 'SendingPausedException') {
                // SES raises this one error for a paused tenant AND for a
                // paused account. Only the first is this customer's doing:
                // that verdict IS the kill switch, mirrored onto the account
                // so the dashboard tells the truth and every rail rejects
                // until an operator acts.
                if ($this->tenantCausedPause($ses, $domain->region, $tenantName)) {
                    $this->record($queued, $user, $domain, null, $from, $recipients, $payload, $channel, 'rejected', self::TENANT_PAUSED_LOG);

                    if (! $user->is_paused) {
                        $user->forceFill(User::pauseAttributes(self::TENANT_PAUSED_REASON, 'ses_tenant', [
                            'rule' => 'ses_sending_paused',
                            'tenant' => $tenantName,
                            'domain' => $domain->domain,
                            'from' => $from,
                            'aws_message' => mb_substr((string) $e->getAwsErrorMessage(), 0, 300),
                        ]))->save();
                        Log::warning('User auto-paused: SES tenant disabled', ['user' => $user->id]);
                    }

                    throw new SendRejected('tenant_paused', 'Sending is paused for reputation reasons. Contact support.', 403);
                }

                // Our SES account in this region is paused, or we could not
                // prove otherwise: never punish the customer on a guess.
                $this->record($queued, $user, $domain, null, $from, $recipients, $payload, $channel, 'failed', self::SENDING_UNAVAILABLE_LOG);
                if (Cache::add("ses:pause-alerted:{$domain->region}", 1, 3600)) {
                    Log::error('SES refused a send as paused and the tenant is not the cause; check the account status in this region', ['region' => $domain->region, 'user' => $user->id, 'tenant' => $tenantName]);
                }

                throw SendRejected::sendingUnavailable();
            }

            $this->record($queued, $user, $domain, null, $from, $recipients, $payload, $channel, 'failed', self::PROVIDER_ERROR_LOG);
            Log::error(in_array($channel, ['broadcast', 'automation'], true) ? 'SES broadcast send failed' : 'SES send failed', ['user' => $user->id, 'error' => $e->getMessage()]);

            throw new SendRejected('provider_error', 'The mail provider could not send this message. Your quota was refunded - it is safe to retry.', 502);
        }
    }

    /**
     * @param  array<string, mixed>  $call
     * @param  array<string, mixed>  $set
     */
    protected function performCall(MailTransport $ses, array $call, ?string $tenantName, array $set): string
    {
        return match ($call['kind']) {
            'raw' => $ses->sendRaw($call['raw'], $call['recipients'], $tenantName, $set),
            // The broadcast shape: one recipient, positional reply-to and
            // headers - kept separate so its SES arguments never change.
            'broadcast' => $ses->sendEmail($call['from'], $call['to'], $call['subject'], $call['html'], null, $call['reply_to'], $tenantName, $call['headers'], $set),
            default => $ses->sendEmail($call['from'], $call['to'], $call['subject'], $call['html'], $call['text'], null, $tenantName, null, $call['options'] + $set),
        };
    }

    /**
     * Park a message the region cannot take right now: a `queued` log row
     * (what the API answers with - 202, never an error), the provider call
     * stored encrypted, and a job that delivers it once there is room.
     *
     * @param  array<string, mixed>  $call
     */
    /** @param  array{stream: int, delay?: int}|null  $bulk  The blast this send belongs to: BulkGate parked it, or let it go before its region turned out full */
    protected function defer(User $user, Domain $domain, string $from, array $recipients, array $payload, string $channel, array $call, string $class, bool $quotaReserved, string $verdict, ?array $bulk = null): SendLog
    {
        $log = $this->logSend($user, $domain, null, $from, $recipients, $payload, $channel, 'queued');

        $deferred = DeferredSend::create([
            'user_id' => $user->id,
            'domain_id' => $domain->id,
            'send_log_id' => $log->id,
            'region' => (string) $domain->region,
            'class' => $class,
            'units' => count($recipients),
            'quota_reserved' => $quotaReserved,
            'payload' => self::packCall($call) + ['from_address' => $from, 'recipients_all' => $recipients]
                + ($bulk !== null ? ['bulk_stream' => $bulk['stream']] : [])
                + ($verdict === self::FAST_LANE ? ['fast_lane' => true] : []),
        ]);

        if ($verdict === BulkGate::VERDICT) {
            DeliverDeferredSend::dispatch($deferred->id)->delay(max(1, (int) ($bulk['delay'] ?? 30)));

            return $log;
        }

        if ($verdict === self::FAST_LANE) {
            DeliverDeferredSend::dispatch($deferred->id)->onQueue(self::FAST_LANE_QUEUE);

            return $log;
        }

        DeliverDeferredSend::dispatch($deferred->id)->delay(RegionThrottle::retryAfter($verdict));

        // Once per region per hour: the operator should raise the SES quota
        // (or the setting) before customers notice the delay.
        if ($verdict !== SendPacing::HOURLY && Cache::add("throttle:alerted:{$domain->region}:{$verdict}", 1, 3600)) {
            Log::warning('Region at its SES limit; sends are being queued', ['region' => $domain->region, 'limit' => $verdict]);
        }

        return $log;
    }

    /**
     * Try to deliver a parked message. Null = done (delivered, or finished
     * with a recorded failure); an int = still no room, try again in that
     * many seconds.
     */
    public function deliverDeferred(DeferredSend $deferred, int $waitMs = 0): ?int
    {
        $log = SendLog::find($deferred->send_log_id);
        $user = $deferred->user;
        $domain = Domain::find($deferred->domain_id);
        $data = $deferred->payload;
        $from = (string) ($data['from_address'] ?? '');
        $recipients = (array) ($data['recipients_all'] ?? []);

        // A previous attempt claimed this message (queued -> sending) and then
        // died - worker killed or timed out mid hand-off. It may have reached
        // the provider, so it is never handed over a second time.
        if ($log && $user && $log->status === 'sending') {
            $this->interruptDeferred($deferred, $log);

            return null;
        }

        if (! $log || ! $user || $log->status !== 'queued') {
            $deferred->delete();

            return null;
        }

        // The same live re-checks a mid-broadcast send gets: an account
        // paused or a domain disabled/transferred while the message waited
        // stops it here - recorded as rejected, quota handed back.
        // Also the domain kill switch (DomainHealth) and suppressions written
        // while it waited (a bounce/complaint from an earlier send, a manual
        // suppression): a backlog must not keep sending past either.
        $suppressed = $this->firstSuppressed($user, $recipients);
        $refusal = match (true) {
            ! $user->isActive() => SendRejected::paused(),
            ! $domain || $domain->user_id !== $user->id || $domain->verification_status !== 'verified' || ! $domain->sending_enabled => SendRejected::domainNotVerified($domain->domain ?? $from),
            $domain->isDisabled() => SendRejected::domainDisabled($domain->domain),
            $suppressed !== null => SendRejected::suppressed($suppressed),
            default => null,
        };
        if ($refusal) {
            $this->finishDeferred($deferred, $log, 'rejected', "{$refusal->reason}: {$refusal->getMessage()}");

            return null;
        }

        // Parked by the bulk guard: its wave decides first.
        if (! empty($data['bulk_stream'])) {
            $wait = app(BulkGate::class)->release((int) $data['bulk_stream'], $deferred->units);
            if ($wait !== null) {
                $deferred->increment('attempts');

                return $wait;
            }
        }

        // Live value, not the flag stored at queue time: fast lane revoked
        // while this waited means it is paced like any other send.
        $verdict = $this->acquireSlot($user, $domain->region, $deferred->units, $deferred->class, $waitMs, pace: $domain->fast_lane_at === null);
        if ($verdict !== null) {
            $this->giveBackWave($deferred, $data);
            $deferred->increment('attempts');

            return RegionThrottle::retryAfter($verdict);
        }

        $call = self::unpackCall($data);

        // Claim the message right before the provider call. Only one attempt
        // can move it out of `queued`; 0 rows = another attempt has it, or it
        // was cancelled/expired meanwhile - stop. A row left in `sending` is
        // what a dead attempt leaves behind (handled at the top).
        $claimed = SendLog::whereKey($log->id)->where('status', 'queued')
            ->update(['status' => 'sending', 'updated_at' => now()]);
        if ($claimed === 0) {
            if ($log->fresh()?->status !== 'sending') {
                $deferred->delete();
            }

            return null;
        }
        $log->forceFill(['status' => 'sending'])->syncOriginalAttribute('status');

        try {
            $messageId = $this->deliver($user, $domain, $call, $from, $recipients, [], $log->channel, $deferred->quota_reserved, $log);
        } catch (SendRejected) {
            // deliver() already recorded the outcome on the row and refunded.
            $deferred->delete();

            return null;
        } catch (RegionBusy $e) {
            // SES refused it for the region's quota: not sent, so the claim
            // goes back and it keeps waiting.
            SendLog::whereKey($log->id)->where('status', 'sending')
                ->update(['status' => 'queued', 'updated_at' => now()]);
            $this->giveBackWave($deferred, $data);
            $deferred->increment('attempts');

            return $e->retryAfter();
        } catch (\Throwable $e) {
            // deliver() turns every other provider error into SendRejected, so
            // anything else was thrown before the provider was called
            // (tenant / configuration-set lookup): hand the claim back so the
            // job's normal retry sends it, instead of failing it as interrupted.
            SendLog::whereKey($log->id)->where('status', 'sending')
                ->update(['status' => 'queued', 'updated_at' => now()]);

            throw $e;
        }

        $this->record($log, $user, $domain, $messageId, $from, $recipients, [], $log->channel, 'accepted');
        $deferred->delete();

        return null;
    }

    /** A parked bulk send passed its wave but found its region full. */
    protected function giveBackWave(DeferredSend $deferred, array $data): void
    {
        if (! empty($data['bulk_stream'])) {
            app(BulkGate::class)->giveBack((int) $data['bulk_stream'], $deferred->units);
        }
    }

    /** Waited DEFER_MAX_HOURS without room: fail it honestly, refund the quota. */
    public function expireDeferred(DeferredSend $deferred): void
    {
        $log = SendLog::find($deferred->send_log_id);

        if ($log && $log->status === 'queued') {
            $this->finishDeferred($deferred, $log, 'failed', self::DEFER_EXPIRED_LOG);
            Log::error('Queued send expired without delivery', ['region' => $deferred->region, 'send_log' => $log->id]);

            return;
        }

        // The job gave up after an attempt died mid hand-off: same outcome
        // as its retry would have reached, never a row stuck in `sending`.
        if ($log && $deferred->user && $log->status === 'sending') {
            $this->interruptDeferred($deferred, $log);

            return;
        }

        $deferred->delete();
    }

    public const INTERRUPTED_LOG = 'interrupted: the worker stopped while handing this message to the provider. It was not sent again, so it may or may not have been delivered.';

    /**
     * The previous attempt died after claiming the message: it may have
     * reached the provider, so it is failed without a resend, the quota is
     * kept (it may have been sent) and the customer is told via email.failed.
     */
    protected function interruptDeferred(DeferredSend $deferred, SendLog $log): void
    {
        $moved = SendLog::whereKey($log->id)->where('status', 'sending')
            ->update(['status' => 'failed', 'error' => self::INTERRUPTED_LOG, 'updated_at' => now()]);

        if ($moved) {
            $log->refresh();
            app(WebhookDispatcher::class)->emit('email.failed', $deferred->user, $log->presentPublic(), "email.failed:{$log->id}");
            Log::warning('Deferred send interrupted mid-delivery; not resent', ['deferred' => $deferred->id, 'send_log' => $log->id]);
        }

        $deferred->delete();
    }

    /**
     * The first of $recipients on the account's suppression list, in one
     * query however many recipients the message has.
     *
     * @param  array<int, mixed>  $recipients
     */
    protected function firstSuppressed(User $user, array $recipients): ?string
    {
        $lowered = array_values(array_unique(array_map(fn ($r) => strtolower(trim((string) $r)), $recipients)));
        if ($lowered === []) {
            return null;
        }

        $hits = Suppression::where('user_id', $user->id)
            ->whereRaw('LOWER(address) IN ('.implode(',', array_fill(0, count($lowered), '?')).')', $lowered)
            ->pluck('address')
            ->map(fn ($a) => strtolower(trim((string) $a)))
            ->flip();

        foreach ($recipients as $rcpt) {
            if ($hits->has(strtolower(trim((string) $rcpt)))) {
                return (string) $rcpt;
            }
        }

        return null;
    }

    /** Refuse a parked message (an operator cancelled its bulk stream); quota refunded. */
    public function cancelDeferred(DeferredSend $deferred, string $error): void
    {
        $log = SendLog::find($deferred->send_log_id);

        if ($log && $log->status === 'queued') {
            $this->finishDeferred($deferred, $log, 'rejected', $error);

            return;
        }

        $deferred->delete();
    }

    protected function finishDeferred(DeferredSend $deferred, SendLog $log, string $status, string $error): void
    {
        if ($deferred->quota_reserved && $deferred->user) {
            QuotaCounter::release($deferred->user, $deferred->units, $deferred->created_at);
        }

        $this->record($log, $deferred->user, null, null, $log->from_address, [], [], $log->channel, $status, $error);
        $deferred->delete();
    }

    /**
     * A new log row, or - for a message that was queued - the queued row
     * moved to its outcome. Webhooks fire the same way either way.
     */
    protected function record(?SendLog $queued, User $user, ?Domain $domain, ?string $messageId, string $from, array $recipients, array $payload, string $channel, string $status, ?string $error = null): SendLog
    {
        if (! $queued) {
            return $this->logSend($user, $domain, $messageId, $from, $recipients, $payload, $channel, $status, $error);
        }

        $queued->forceFill(['ses_message_id' => $messageId, 'status' => $status, 'error' => $error])->save();
        $this->emitFor($user, $queued);

        // The caller was told 202 `queued`, so a refusal discovered later is
        // news to them: unlike a synchronous rejection it gets email.failed.
        if ($status === 'rejected') {
            app(WebhookDispatcher::class)->emit('email.failed', $user, $queued->presentPublic(), "email.failed:{$queued->id}");
        }

        return $queued;
    }

    /** @param  array<string, mixed>  $call */
    protected static function packCall(array $call): array
    {
        foreach ($call['options']['attachments'] ?? [] as $i => $a) {
            $call['options']['attachments'][$i]['content'] = base64_encode((string) $a['content']);
        }

        return ['call' => $call];
    }

    /** @param  array<string, mixed>  $data */
    protected static function unpackCall(array $data): array
    {
        $call = (array) $data['call'];
        foreach ($call['options']['attachments'] ?? [] as $i => $a) {
            $call['options']['attachments'][$i]['content'] = base64_decode((string) $a['content'], true);
        }

        return $call;
    }

    /** Tripped for 10 minutes when SES refuses the set itself (see sendWithConfigSet). */
    public const SET_BREAKER_KEY = 'ses:config-set-refused';

    /**
     * The breaker is per region (an IAM gap or a missing set in one region
     * says nothing about another); the default region keeps the bare key.
     */
    public static function setBreakerKey(?string $region): string
    {
        return ($region === null || $region === SesRegions::default())
            ? self::SET_BREAKER_KEY
            : self::SET_BREAKER_KEY.':'.$region;
    }

    /**
     * The TenantName a send from $domain carries: only when BOTH the user's
     * tenant in the domain's region and this identity's association are
     * confirmed in SES - a half-configured tenant must never break sending.
     */
    /**
     * Did SES refuse the send because of THIS customer's tenant? True only on
     * positive evidence: the region's account is not shut down and SES reports
     * the tenant DISABLED. A failed lookup is no evidence, so it answers false.
     * The account status is cached briefly because during an account pause
     * every send lands here.
     */
    protected function tenantCausedPause(MailTransport $ses, ?string $region, ?string $tenantName): bool
    {
        if (! $tenantName || ! $ses instanceof SesClient) {
            return false;
        }

        $account = Cache::remember("ses:enforcement-status:{$region}", 60, fn () => $ses->accountEnforcementStatus() ?? 'UNKNOWN');

        return $account !== 'SHUTDOWN' && $ses->getTenantSendingStatus($tenantName) === 'DISABLED';
    }

    protected function tenantFor(User $user, Domain $domain): ?string
    {
        return ($user->sesStamps($domain->region)['tenant_at'] && $domain->ses_tenant_at)
            ? $user->sesTenantName()
            : null;
    }

    /**
     * The SES call with the configuration-set options, and the promise that
     * the set can never fail a send: when SES refuses the SET ITSELF - an
     * IAM action nobody knew about (2026-09-10: every send died on
     * ses:ApplyTrackingConfigurationOverrides), an association not there
     * yet, a deleted set - retry once without it and trip a 10-minute
     * breaker so the following sends skip it outright. Identity notification
     * topics keep reporting for those messages. Every other SES error
     * propagates exactly as before.
     *
     * @param  array<string, mixed>  $setOptions  From sesOptions(); [] = nothing to fall back from.
     * @param  callable(array<string, mixed>): string  $send
     */
    protected function sendWithConfigSet(Domain $domain, array $setOptions, callable $send): string
    {
        if (! $setOptions) {
            return $send([]);
        }

        try {
            return $send($setOptions);
        } catch (AwsException $e) {
            if (! self::refusedConfigurationSet($e)) {
                throw $e;
            }

            Cache::put(self::setBreakerKey($domain->region), $e->getAwsErrorMessage() ?? $e->getMessage(), now()->addMinutes(10));
            Log::warning('SES refused the configuration set; sending without it for 10 minutes', ['region' => $domain->region, 'error' => $e->getMessage()]);

            return $send([]);
        }
    }

    /**
     * SES refused because the region's 24-hour quota is used up. The same
     * error code also covers the per-second rate, so the message decides.
     * Only SES's own code + parsed message count: the full exception text can
     * echo what a customer sent, and this holds the region for everyone.
     */
    public static function isDailyQuotaExceeded(\Throwable $e): bool
    {
        return $e instanceof AwsException
            && $e->getAwsErrorCode() === 'TooManyRequestsException'
            && preg_match('/^daily message quota exceeded\b/i', trim((string) $e->getAwsErrorMessage())) === 1;
    }

    /** An SES refusal that is ABOUT the configuration set / tracking override, not the message. */
    public static function refusedConfigurationSet(AwsException $e): bool
    {
        $message = strtolower(($e->getAwsErrorMessage() ?? '').' '.$e->getMessage());

        return match ($e->getAwsErrorCode()) {
            'AccessDeniedException' => str_contains($message, 'configurationoverrides') || str_contains($message, 'configuration set') || str_contains($message, 'configurationset'),
            'BadRequestException', 'NotFoundException' => str_contains($message, 'configuration set') || str_contains($message, 'configurationset'),
            default => false,
        };
    }

    /**
     * Configuration-set options for one send. The set (and the tracking
     * override from the domain) rides along only when it can never fail the
     * send: always without a TenantName; with a TenantName only once the
     * tenant has the set associated (users.ses_config_set equals the set
     * name) - SES refuses a tenant send that references an unassociated set.
     * An empty SES_CONFIGURATION_SET turns the feature off and sends fall
     * back to the per-identity notification topics.
     *
     * @return array{configuration_set?: string, tracking?: array{opens: bool, clicks: bool}}
     */
    protected function sesOptions(User $user, ?Domain $domain, ?string $tenantName): array
    {
        $set = config('services.ses.configuration_set') ?: null;
        $region = $domain?->region;

        if (! $set || Cache::has(self::setBreakerKey($region))) {
            return [];
        }

        // A domain with a verified custom tracking subdomain sends through
        // its own set (TrackingDomains), which is associated with the tenant
        // before it is ever recorded on the row.
        if ($domain?->ses_config_set && $domain->tracking_status === 'verified') {
            $set = $domain->ses_config_set;
        } elseif ($tenantName && $user->sesStamps($region)['config_set'] !== $set) {
            return [];
        }

        return [
            'configuration_set' => $set,
            'tracking' => [
                'opens' => (bool) $domain?->track_opens,
                'clicks' => (bool) $domain?->track_clicks,
            ],
        ];
    }

    /**
     * Broadcast (marketing) sends: one recipient per call, NO transactional
     * quota - the marketing contact cap and free-tier send cap are enforced
     * upstream by BroadcastController / SendBroadcastChunk. Every other rail
     * from send() still applies: kill switch, verified domain, suppression,
     * tenant. Kept as its own method (not options on send()) so the
     * transactional pipeline stays byte-for-byte untouched.
     *
     * @param  array{from: string, from_name?: ?string, to: string, subject: ?string, html: ?string, reply_to?: ?string, headers?: array<string, string>}  $payload
     *
     * @throws SendRejected
     * @throws RegionBusy only when $yieldWhenBusy
     */
    public function sendBroadcast(User $user, Domain $domain, array $payload, string $channel = 'broadcast', bool $yieldWhenBusy = false): SendLog
    {
        [$from, $recipients] = $this->assertBroadcastSendable($user, $domain, $payload, $channel);

        $call = [
            'kind' => 'broadcast',
            'from' => $this->friendlyFrom($from, $payload['from_name'] ?? null),
            'to' => $recipients,
            'subject' => $payload['subject'] ?? '(no subject)',
            'html' => self::providerHtml($payload['html'] ?? null),
            'reply_to' => $payload['reply_to'] ?? null,
            'headers' => $payload['headers'] ?? null,
        ];

        // Bulk traffic leaves the region's transactional reserve free. A
        // broadcast chunk asks to YIELD (it keeps the recipient pending and
        // comes back); everything else (automations, test sends) is parked
        // as `queued` like a transactional send.
        $busy = $this->acquireSlot($user, $domain->region, 1, RegionThrottle::BULK, self::THROTTLE_WAIT_MS);
        if ($busy !== null) {
            if ($yieldWhenBusy) {
                throw new RegionBusy((string) $domain->region, $busy);
            }

            return $this->defer($user, $domain, $from, $recipients, $payload, $channel, $call, RegionThrottle::BULK, false, $busy);
        }

        // Nothing reserved against the transactional quota on this path.
        try {
            $messageId = $this->deliver($user, $domain, $call, $from, $recipients, $payload, $channel, false, null);
        } catch (RegionBusy $e) {
            if ($yieldWhenBusy) {
                throw $e;
            }

            return $this->defer($user, $domain, $from, $recipients, $payload, $channel, $call, RegionThrottle::BULK, false, $e->verdict);
        }

        return $this->logSend($user, $domain, $messageId, $from, $recipients, $payload, $channel, 'accepted');
    }

    /**
     * The rails every broadcast-class send passes before it may leave
     * (direct or through the send plane). A refusal is logged as a
     * `rejected` row and rethrown.
     *
     * @return array{0: string, 1: list<string>} [from, recipients]
     *
     * @throws SendRejected
     */
    protected function assertBroadcastSendable(User $user, Domain $domain, array $payload, string $channel): array
    {
        $from = self::parseSender((string) $payload['from'])[0];
        $recipients = [$this->normalizeAddress($payload['to'])];

        try {
            if (! $user->isActive()) {
                throw SendRejected::paused();
            }

            if ($from === '') {
                throw self::invalidFrom();
            }

            // The From must resolve to THIS domain for THIS user: the caller
            // hands in a Domain chosen earlier (send-click, automation
            // config), and the From it pairs it with may have changed since.
            $this->assertFromOnDomain($user, $domain, $from);

            // The domain was validated at send-click; re-check the live row so
            // a mid-broadcast disable (operator action, failed re-verify)
            // stops the remaining fan-out.
            if ($domain->verification_status !== 'verified' || ! $domain->sending_enabled) {
                throw SendRejected::domainNotVerified($domain->domain);
            }
            if ($domain->isDisabled()) {
                throw SendRejected::domainDisabled($domain->domain);
            }

            if (Suppression::isSuppressedFor($user, $recipients[0])) {
                throw SendRejected::suppressed($recipients[0]);
            }

            // A broadcast fan-out had its content scanned ONCE at
            // BroadcastPreflight (per template, not per recipient), so only the
            // cheap sender check repeats here. Automations and test sends skip
            // the preflight and get the full scan.
            if ($channel === 'broadcast') {
                app(SendGuard::class)->assertSender($user, $from, $payload['from_name'] ?? null, ['channel' => $channel]);
            } else {
                app(SendGuard::class)->assertSendable($user, $from, $payload['from_name'] ?? null, $payload['subject'] ?? null, $payload['html'] ?? null, null, ['channel' => $channel]);
            }
        } catch (SendRejected $e) {
            $this->logSend($user, $domain, null, $from, $recipients, $payload, $channel, 'rejected', "{$e->reason}: {$e->getMessage()}");

            throw $e;
        }

        return [$from, $recipients];
    }

    /**
     * The SES request shared by every recipient of one broadcast through the
     * send plane, plus the template the Lambda sender renders per recipient
     * (BroadcastHtml::template: merge tags left in). Tenant and configuration
     * set are resolved now, by the same rules deliver() applies to a direct
     * send; the Lambda falls back without the set exactly like
     * sendWithConfigSet().
     *
     * @return array{base: array<string, mixed>, html: string, subject: string}
     */
    public function broadcastTemplate(User $user, Domain $domain, Broadcast $broadcast, bool $freeTier): array
    {
        $ses = $this->ses->forRegion($domain->region);
        if (! $ses instanceof SesClient) {
            throw new \LogicException('The send plane needs the SES transport.');
        }

        $tenantName = $this->tenantFor($user, $domain);
        $set = $this->sesOptions($user, $domain, $tenantName);
        $from = self::parseSender((string) $broadcast->from_address)[0];

        $base = $ses->simpleEmailArgs(
            $this->friendlyFrom($from, $broadcast->from_name),
            [], '', null, null, $broadcast->reply_to ?: null, $tenantName, null, $set,
        );
        unset($base['Destination'], $base['Content']);

        return [
            'base' => $base,
            'html' => (string) self::providerHtml(BroadcastHtml::template((string) ($broadcast->html ?? ''), (string) $broadcast->editor_mode, $freeTier)),
            'subject' => (string) ($broadcast->subject ?? ''),
        ];
    }

    /**
     * A broadcast recipient handed to the region's send plane instead of SES:
     * the same rails as sendBroadcast(), a bulk slot from RegionThrottle (the
     * plane is paced HERE, sharing the counters direct transactional sends
     * use), a `queued` log row, and the message buffered on SendPlane for the
     * caller to flush. The outcome arrives later through applyPlaneResult().
     *
     * @param  array{from: string, from_name?: ?string, to: string, subject: ?string, html: ?string}  $payload  as sendBroadcast() (html = this recipient's render, for insights)
     * @param  array{tpl: string, values: array<string, string>, headers: list<array{Name: string, Value: string}>}  $message
     *
     * @throws SendRejected
     * @throws RegionBusy
     */
    public function queueBroadcast(User $user, Domain $domain, array $payload, array $message, SendPlane $plane): SendLog
    {
        [$from, $recipients] = $this->assertBroadcastSendable($user, $domain, $payload, 'broadcast');

        $busy = $this->acquireSlot($user, $domain->region, 1, RegionThrottle::BULK, self::THROTTLE_WAIT_MS);
        if ($busy !== null) {
            throw new RegionBusy((string) $domain->region, $busy);
        }

        $log = $this->logSend($user, $domain, null, $from, $recipients, $payload, 'broadcast', 'queued');
        $plane->push((string) $domain->region, $log->id, ['to' => $recipients[0]] + $message);

        return $log;
    }

    /**
     * Undo queueBroadcast() for a message SQS never took: nothing reached
     * SES, so the row goes and the region slot comes back.
     */
    public function unqueueBroadcast(SendLog $log, ?string $region): void
    {
        $user = $log->user;
        SendLog::whereKey($log->id)->where('status', 'queued')->delete();
        $this->throttle()->release($region, 1);
        if ($user) {
            app(SendPacing::class)->release($user, 1);
        }
    }

    /** SES says the region's 24-hour quota is used up: stop trying it for a while, tell the operator hourly. */
    protected function holdRegion(?string $region): void
    {
        $this->throttle()->markDailyFull($region);
        if (Cache::add("ses:daily-quota-alerted:{$region}", 1, 3600)) {
            Log::error('SES 24-hour quota used up; sends are being queued', ['region' => $region]);
        }
    }

    /**
     * The send plane found the region's 24-hour quota used up: the message
     * never left, so it is as if it was never handed over - the log row goes,
     * the recipient is pending again and the broadcast's chain sends it once
     * there is room. A broadcast that ended meanwhile skips it.
     *
     * @return 'requeued'|null  null = already applied / unknown row
     */
    protected function requeuePlaneMessage(int $id): ?string
    {
        $log = SendLog::with(['user', 'domain'])->find($id);
        if (! $log || $log->channel !== 'broadcast') {
            return null;
        }

        $won = DB::transaction(function () use ($id) {
            $recipient = BroadcastRecipient::with('broadcast')->where('send_log_id', $id)->lockForUpdate()->first();
            if (SendLog::whereKey($id)->where('status', 'queued')->delete() === 0) {
                return false;
            }
            if ($recipient) {
                $live = in_array($recipient->broadcast?->status, ['sending', 'paused'], true);
                $recipient->forceFill([
                    'status' => $live ? 'pending' : 'skipped',
                    'error' => $live ? null : 'sending_stopped',
                    'send_log_id' => null,
                ])->save();
            }

            return true;
        });
        if (! $won) {
            return null;
        }

        $this->throttle()->release($log->domain?->region, 1);
        if ($log->domain) {
            $this->holdRegion($log->domain->region);
        }
        if ($log->user) {
            app(SendPacing::class)->release($log->user, 1);
            if (app(QuotaPolicy::class)->marketingSendCap($log->user) !== null) {
                QuotaCounter::releaseMarketingFor($log->user, QuotaCounter::marketingMonthKey($log->created_at));
            }
        }

        return 'requeued';
    }

    /**
     * One Lambda result (infra/send-plane core.mjs result()) applied to its
     * `queued` row - exactly once: the status guard makes a replayed or
     * duplicate result a no-op. accepted -> email.sent; failed -> the same
     * outcome a direct send's provider failure records, and SendingPaused
     * goes through the same tenant check as deliver().
     *
     * @param  array<string, mixed>  $result
     * @return 'accepted'|'failed'|'requeued'|null  null = already applied / unknown row
     */
    public function applyPlaneResult(array $result): ?string
    {
        $id = (int) ($result['send_log_id'] ?? 0);
        $status = ($result['status'] ?? null) === 'accepted' ? 'accepted' : 'failed';
        $code = (string) ($result['error_code'] ?? '');

        if ($status === 'failed' && $code === 'daily_quota') {
            return $this->requeuePlaneMessage($id);
        }

        $error = match (true) {
            $status === 'accepted' => null,
            $code === 'interrupted' => 'interrupted: The sender stopped mid-send; the message was not sent again.',
            $code === 'stuck' => 'stuck: No result came back from the sender; the message was not sent again.',
            default => self::PROVIDER_ERROR_LOG,
        };

        $won = SendLog::whereKey($id)->where('status', 'queued')->update([
            'status' => $status,
            'ses_message_id' => $status === 'accepted' ? ((string) ($result['message_id'] ?? '') ?: null) : null,
            'error' => $error,
            'updated_at' => now(),
        ]);
        if ($won === 0) {
            return null;
        }

        // The fan-out row. `sending` = the chunk died after SQS took it;
        // `failed/interrupted` = broadcasts:reap or failed() got there first.
        // Either way this result is the truth about the message.
        BroadcastRecipient::where('send_log_id', $id)
            ->where(fn ($q) => $q->whereIn('status', ['sending', 'queued'])
                ->orWhere(fn ($q) => $q->where('status', 'failed')->where('error', 'interrupted')))
            ->update([
                'status' => $status === 'accepted' ? 'sent' : 'failed',
                'error' => $status === 'accepted' ? null : (in_array($code, ['interrupted', 'stuck'], true) ? $code : 'provider_error'),
                'updated_at' => now(),
            ]);

        $log = SendLog::with(['user', 'domain'])->find($id);
        if (! $log || ! $log->user) {
            return $status;
        }

        if ($status === 'failed') {
            $this->throttle()->release($log->domain?->region, 1);

            // The free tier's monthly broadcast unit, reserved by the chunk,
            // comes back for a message that did not go out - as for a direct
            // send (SendBroadcastChunk's finally).
            if (app(QuotaPolicy::class)->marketingSendCap($log->user) !== null) {
                QuotaCounter::releaseMarketingFor($log->user, QuotaCounter::marketingMonthKey($log->created_at));
            }

            if ($code === 'SendingPausedException' && $log->domain) {
                $this->planeSendingPaused($log);
            } elseif (! in_array($code, ['interrupted', 'stuck'], true)) {
                Log::error('SES broadcast send failed', ['user' => $log->user_id, 'send_log' => $log->id, 'error' => $code.': '.mb_substr((string) ($result['error_message'] ?? ''), 0, 300)]);
            }
        }

        $this->emitFor($log->user, $log);

        return $status;
    }

    /** deliver()'s SendingPausedException handling, for a plane result. */
    protected function planeSendingPaused(SendLog $log): void
    {
        $user = $log->user;
        $domain = $log->domain;
        $ses = $this->ses->forRegion($domain->region);
        $tenantName = $ses->supports(Capability::TENANTS) ? $this->tenantFor($user, $domain) : null;

        if ($this->tenantCausedPause($ses, $domain->region, $tenantName)) {
            $log->forceFill(['status' => 'rejected', 'error' => self::TENANT_PAUSED_LOG])->save();
            if (! $user->is_paused) {
                $user->forceFill(User::pauseAttributes(self::TENANT_PAUSED_REASON, 'ses_tenant', [
                    'rule' => 'ses_sending_paused',
                    'tenant' => $tenantName,
                    'domain' => $domain->domain,
                    'from' => $log->from_address,
                ]))->save();
                Log::warning('User auto-paused: SES tenant disabled', ['user' => $user->id]);
            }

            return;
        }

        $log->forceFill(['error' => self::SENDING_UNAVAILABLE_LOG])->save();
        if (Cache::add("ses:pause-alerted:{$domain->region}", 1, 3600)) {
            Log::error('SES refused a send as paused and the tenant is not the cause; check the account status in this region', ['region' => $domain->region, 'user' => $user->id, 'tenant' => $tenantName]);
        }
    }

    /**
     * The sender's host must resolve (most specific verified match, the
     * same rule send() uses) to exactly $domain, owned by $user. An exact
     * host match on the user's own row needs no query - nothing can be more
     * specific than the host itself - which keeps the broadcast fan-out cheap.
     *
     * @throws SendRejected
     */
    protected function assertFromOnDomain(User $user, Domain $domain, string $from): void
    {
        $host = strtolower(substr(strrchr($from, '@') ?: '', 1));

        if ($domain->user_id === $user->id && $host !== '' && $host === strtolower((string) $domain->domain)) {
            return;
        }

        if ($domain->user_id !== $user->id || $this->resolveVerifiedDomain($user, $from)->id !== $domain->id) {
            throw new SendRejected('from_domain_mismatch', "The from address '{$from}' is not on the sending domain '{$domain->domain}'.", 422);
        }
    }

    public function resolveVerifiedDomain(User $user, string $from): Domain
    {
        $host = strtolower(substr(strrchr($from, '@') ?: '', 1));

        // Match the sending host against the user's own verified domains, most
        // specific first: an exact match wins, otherwise fall back to a verified
        // *parent* domain. SES DKIM-signs subdomains under a verified parent
        // identity, so a customer who verified example.com can send from
        // news.example.com with no extra setup. This is safe for tenancy: it only
        // ever matches domains THIS user verified (proving DNS control, which
        // covers subdomains), and only walks parent -> child, so verifying a
        // subdomain never grants the parent or a sibling.
        $candidates = $this->hostAndParents($host);

        $domain = $user->domains()
            ->whereIn('domain', $candidates)
            ->where('verification_status', 'verified')
            ->where('sending_enabled', true)
            ->orderByRaw('LENGTH(domain) DESC') // prefer the most specific match
            ->first();

        if (! $domain) {
            throw SendRejected::domainNotVerified($host ?: $from);
        }

        // Disabled on its own rates (DomainHealth). The most specific match
        // decides: a disabled subdomain never falls back to its parent.
        if ($domain->isDisabled()) {
            throw SendRejected::domainDisabled($domain->domain);
        }

        return $domain;
    }

    /**
     * The host itself plus each parent domain, most specific first, excluding
     * the bare TLD. e.g. "news.acme-events.com" -> ["news.acme-events.com", "acme-events.com"].
     *
     * @return array<int, string>
     */
    protected function hostAndParents(string $host): array
    {
        $labels = array_values(array_filter(explode('.', $host)));
        $candidates = [];

        // Stop before the last label so a bare TLD ("my") is never a candidate.
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $candidates[] = implode('.', array_slice($labels, $i));
        }

        return $candidates;
    }

    /**
     * Customers opt a link out of click tracking with our own attribute,
     * data-no-track, so nothing they write names the mail provider; this
     * maps it to the provider's attribute at the last moment. Links that
     * already carry the provider's form keep working unchanged.
     */
    public static function providerHtml(?string $html): ?string
    {
        if ($html === null || stripos($html, 'data-no-track') === false) {
            return $html;
        }

        return preg_replace('/(<a\b[^>]*?)\sdata-no-track(?:=(["\'])[^"\']*\2)?/i', '$1 ses:no-track', $html) ?? $html;
    }

    protected function logSend(User $user, ?Domain $domain, ?string $messageId, string $from, array $recipients, array $payload, string $channel, string $status, ?string $error = null): SendLog
    {
        $log = $user->sendLogs()->create([
            'domain_id' => $domain?->id,
            'ses_message_id' => $messageId,
            'from_address' => $from,
            'to_address' => $recipients[0] ?? '',
            'subject' => $payload['subject'] ?? null,
            'channel' => $channel,
            'status' => $status,
            'error' => $error,
            // (array) wraps the broadcast path's bare strings.
            'recipients' => [
                'to' => array_values((array) ($payload['to'] ?? [])),
                'cc' => array_values((array) ($payload['cc'] ?? [])),
                'bcc' => array_values((array) ($payload['bcc'] ?? [])),
            ],
            'reply_to' => array_values(array_filter((array) ($payload['reply_to'] ?? []))) ?: null,
            'tags' => ($payload['tags'] ?? []) ?: null,
            // Customer headers only - a broadcast's List-Unsubscribe pair is ours.
            'headers' => in_array($channel, ['broadcast', 'automation'], true) ? null : (($payload['headers'] ?? []) ?: null),
            // Metadata only, never content (see send()).
            'attachments' => ($payload['attachments_meta'] ?? []) ?: null,
            // Facts for Deliverability Insights (size, plain text, link
            // hosts) - never the body itself. Not for refusals.
            'insights' => $status === 'rejected' ? null : DeliverabilityInsights::snapshot($payload),
        ]);

        $this->emitFor($user, $log);

        return $log;
    }

    /**
     * Event hook. accepted -> email.sent, failed -> email.failed; never for
     * rejected - a refusal by our own rails is a 4xx the caller already saw -
     * and never for queued: email.sent fires when the message really leaves.
     */
    protected function emitFor(User $user, SendLog $log): void
    {
        if ($log->status === 'accepted') {
            app(WebhookDispatcher::class)->emit('email.sent', $user, $log->presentPublic(), "email.sent:{$log->id}");
        } elseif ($log->status === 'failed') {
            app(WebhookDispatcher::class)->emit('email.failed', $user, $log->presentPublic(), "email.failed:{$log->id}");
        }
    }

    /**
     * Which sandbox mailbox an address is, or null for a real address.
     * Case-insensitive, +label allowed (delivered+order42@...).
     */
    public static function sandboxOutcome(string $address): ?string
    {
        $pattern = '/^(delivered|bounced|complained|suppressed)(\+[^@]*)?@'.preg_quote(Brand::sandboxDomain(), '/').'$/i';

        return preg_match($pattern, trim($address), $m) ? strtolower($m[1]) : null;
    }

    public static function isSandboxAddress(string $address): bool
    {
        return str_ends_with(strtolower(trim($address)), '@'.Brand::sandboxDomain());
    }

    /**
     * null for a real message; otherwise the one outcome the message gets
     * (suppressed > complained > bounced > delivered - one row, one status,
     * the way a real message with one bouncing recipient flips to bounced).
     *
     * @param  list<string>  $recipients
     *
     * @throws SendRejected
     */
    protected function classifySandbox(array $recipients): ?string
    {
        $sandbox = array_values(array_filter($recipients, fn (string $a) => self::isSandboxAddress($a)));

        if ($sandbox === []) {
            return null;
        }

        if (count($sandbox) !== count($recipients)) {
            throw SendRejected::sandboxMixedRecipients();
        }

        $outcomes = [];
        foreach ($sandbox as $address) {
            $outcome = self::sandboxOutcome($address);
            if ($outcome === null) {
                throw SendRejected::sandboxUnknownAddress($address);
            }
            $outcomes[] = $outcome;
        }

        foreach (['suppressed', 'complained', 'bounced', 'delivered'] as $outcome) {
            if (in_array($outcome, $outcomes, true)) {
                return $outcome;
            }
        }

        return null;
    }

    /** @param  list<string>  $recipients */
    protected function firstSandboxAddress(array $recipients, string $outcome): string
    {
        foreach ($recipients as $address) {
            if (self::sandboxOutcome($address) === $outcome) {
                return $address;
            }
        }

        return $recipients[0] ?? '';
    }

    /**
     * The sandbox lifecycle: an accepted row (email.sent), then the simulated
     * SES verdict (email.delivered / bounced / complained) - the same events a
     * real message produces, so a customer can test their webhook handling
     * end to end. No SES, no quota, no suppression row, no reputation maths,
     * no contact unsubscribe.
     *
     * @param  list<string>  $recipients
     */
    protected function completeSandbox(User $user, ?Domain $domain, string $from, array $payload, array $recipients, string $outcome): SendLog
    {
        $log = $this->logSend($user, $domain, 'sandbox-'.Str::ulid(), $from, $recipients, $payload, 'sandbox', 'accepted');
        $now = now()->toIso8601String();
        $target = $this->firstSandboxAddress($recipients, $outcome);
        $dispatcher = app(WebhookDispatcher::class);

        switch ($outcome) {
            case 'delivered':
                $log->update(['status' => 'delivered']);
                $dispatcher->emit('email.delivered', $user, $log->presentPublic() + ['delivery' => [
                    'timestamp' => $now,
                    'smtp_response' => '250 2.0.0 OK (sandbox)',
                    'recipients' => $recipients,
                ]], "email.delivered:{$log->id}");
                break;

            case 'bounced':
                $log->update(['status' => 'bounced']);
                $dispatcher->emit('email.bounced', $user, $log->presentPublic() + ['bounce' => [
                    'type' => 'Permanent',
                    'sub_type' => 'General',
                    'diagnostic_code' => 'smtp; 550 5.1.1 user unknown (sandbox)',
                    'recipient' => $target,
                    'timestamp' => $now,
                ]], "email.bounced:{$log->id}:{$target}");
                break;

            case 'complained':
                $log->update(['status' => 'complained']);
                $dispatcher->emit('email.complained', $user, $log->presentPublic() + ['complaint' => [
                    'feedback_type' => 'abuse',
                    'recipient' => $target,
                    'timestamp' => $now,
                ]], "email.complained:{$log->id}:{$target}");
                break;
        }

        return $log;
    }

    /**
     * A string or list of "Name <addr>" / bare addresses -> unique bare list.
     *
     * @return list<string>
     */
    protected function addressList(string|array|null $value): array
    {
        $list = array_map(fn ($a) => $this->normalizeAddress((string) $a), (array) ($value ?? []));

        return array_values(array_unique(array_filter($list, fn (string $a) => $a !== '')));
    }

    /**
     * Customer headers: refuse the protected names, require SES's header-name
     * charset, collapse every control character (CR/LF included - header
     * injection) and MIME-encode non-ASCII values, like friendlyFrom().
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     *
     * @throws SendRejected
     */
    protected function sanitizeHeaders(array $headers): array
    {
        $clean = [];

        foreach ($headers as $name => $value) {
            $name = trim((string) $name);
            $lower = strtolower($name);

            if ($name === ''
                || in_array($lower, self::PROTECTED_HEADERS, true)
                || str_starts_with($lower, 'x-ses-')
                || ! preg_match('/^[!-9;-@A-~]{1,126}$/', $name)) {
                throw SendRejected::invalidHeader($name === '' ? '(empty)' : $name);
            }

            $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));
            if ($value === '') {
                continue;
            }
            if (preg_match('/[^\x20-\x7E]/', $value)) {
                $value = mb_encode_mimeheader($value, 'UTF-8', 'B');
            }
            if (strlen($value) > 995) {
                throw SendRejected::invalidHeader($name, 'has a value longer than 995 characters');
            }

            $clean[$name] = $value;
        }

        if (count($clean) > SesClient::MAX_HEADERS) {
            throw SendRejected::tooManyHeaders(SesClient::MAX_HEADERS);
        }

        return $clean;
    }

    /**
     * Tags arrive as the API's [{name, value}] list or as a name => value map
     * and are kept as the MAP (the shape send_logs.tags stores - see
     * SendLog::scopeWithTag).
     *
     * @return array<string, string>
     */
    protected function normalizeTags(array $tags): array
    {
        $map = [];

        foreach ($tags as $key => $tag) {
            if (is_array($tag)) {
                $name = trim((string) ($tag['name'] ?? ''));
                $value = trim((string) ($tag['value'] ?? ''));
            } else {
                $name = trim((string) $key);
                $value = trim((string) $tag);
            }

            if ($name !== '') {
                $map[$name] = $value;
            }
        }

        return $map;
    }

    /**
     * Tag names Sendscape sets itself on the wire: `sl` = the send log id
     * the send plane's Lambda adds, which SendPlaneEvents reads.
     */
    public const RESERVED_TAGS = ['sl'];

    /**
     * SES's own tag charset. Also what makes a tag name safe to interpolate
     * into the JSON path scopeWithTag builds.
     *
     * @param  array<string, string>  $tags
     *
     * @throws SendRejected
     */
    protected function assertTags(array $tags): void
    {
        foreach ($tags as $name => $value) {
            if (in_array(strtolower((string) $name), self::RESERVED_TAGS, true)) {
                throw new SendRejected('invalid_tag', "The tag name '{$name}' is reserved by Sendscape. Use another name.", 422);
            }
            if (! preg_match(self::TAG_PATTERN, (string) $name) || ! preg_match(self::TAG_PATTERN, (string) $value)) {
                throw SendRejected::invalidTag((string) $name);
            }
        }
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{name: string, value: string}>
     */
    protected function tagsAsList(array $map): array
    {
        return collect($map)->map(fn ($v, $n) => ['name' => (string) $n, 'value' => (string) $v])->values()->all();
    }

    /**
     * attachments[].upload_id -> base64 content, read from this account's
     * ready uploads (UploadStorage). Runs after the same rails as the URL
     * fetch; the byte budget is enforced by decodeAttachments().
     *
     * @param  list<array<string, mixed>>  $attachments
     * @return list<array<string, mixed>>
     *
     * @throws SendRejected
     */
    protected function resolveUploads(array $attachments, User $user): array
    {
        $uploads = app(UploadStorage::class);

        foreach ($attachments as $i => $a) {
            if (! is_array($a) || empty($a['upload_id'])) {
                continue;
            }

            [$bytes, $type] = $uploads->bytesFor($user, (string) $a['upload_id'], (string) ($a['filename'] ?? ''));
            unset($a['upload_id']);
            $a['content'] = base64_encode($bytes);
            if (empty($a['content_type']) && $type) {
                $a['content_type'] = $type;
            }
            $attachments[$i] = $a;
        }

        return $attachments;
    }

    /**
     * Strict-decode the base64 content, enforce the per-message byte budget,
     * and split the result into what SES gets (bytes) and what the log keeps
     * (filename, type, size).
     *
     * @param  list<array<string, mixed>>  $attachments
     * @return array{0: list<array{content: string, filename: string, content_type: ?string, content_id: ?string, disposition: ?string}>, 1: list<array{filename: string, content_type: ?string, size: int}>}
     *
     * @throws SendRejected
     */
    protected function decodeAttachments(array $attachments): array
    {
        if (count($attachments) > self::MAX_ATTACHMENTS_PER_MESSAGE) {
            throw SendRejected::tooManyAttachments(self::MAX_ATTACHMENTS_PER_MESSAGE);
        }

        $decoded = [];
        $meta = [];
        $total = 0;

        foreach (array_values($attachments) as $i => $a) {
            $a = is_array($a) ? $a : [];
            $filename = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) ($a['filename'] ?? '')));
            if ($filename === '' || strlen($filename) > 255) {
                throw SendRejected::invalidAttachment($filename === '' ? "#{$i}" : $filename, 'filename is required and must be at most 255 characters');
            }

            $bytes = base64_decode((string) ($a['content'] ?? ''), true);
            if ($bytes === false || $bytes === '') {
                throw SendRejected::invalidAttachment($filename, 'content must be non-empty base64');
            }

            $total += strlen($bytes);
            if ($total > self::MAX_ATTACHMENT_TOTAL_BYTES) {
                throw SendRejected::attachmentsTooLarge(self::MAX_ATTACHMENT_TOTAL_BYTES);
            }

            $contentType = isset($a['content_type']) && trim((string) $a['content_type']) !== '' ? trim((string) $a['content_type']) : null;
            if ($contentType !== null && (strlen($contentType) > 78 || ! preg_match('#^[\w.+-]+/[\w.+-]+$#', $contentType))) {
                throw SendRejected::invalidAttachment($filename, 'content_type must be a media type of at most 78 characters');
            }

            $contentId = isset($a['content_id']) && trim((string) $a['content_id']) !== '' ? trim((string) $a['content_id']) : null;
            if ($contentId !== null && (strlen($contentId) > 78 || preg_match('/[\s<>]/', $contentId))) {
                throw SendRejected::invalidAttachment($filename, 'content_id must be at most 78 characters with no spaces or angle brackets');
            }

            $decoded[] = [
                'content' => $bytes,
                'filename' => $filename,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'disposition' => isset($a['disposition']) ? (string) $a['disposition'] : null,
            ];
            $meta[] = ['filename' => $filename, 'content_type' => $contentType, 'size' => strlen($bytes)];
        }

        return [$decoded, $meta];
    }

    public function normalizeAddress(string $address): string
    {
        // Accept "Name <addr@x>" or bare "addr@x".
        if (preg_match('/<([^>]+)>/', $address, $m)) {
            return trim($m[1]);
        }

        return trim($address);
    }

    /**
     * Split "Name <addr@x>" (or bare "addr@x") into [address, name|null].
     *
     * @return array{0: string, 1: ?string}
     */
    public function parseAddress(string $address): array
    {
        if (preg_match('/^\s*(.*?)\s*<([^>]+)>\s*$/s', $address, $m)) {
            $name = trim($m[1], " \t\"'");

            return [trim($m[2]), $name !== '' ? $name : null];
        }

        return [trim($address), null];
    }

    /**
     * Strict parse of a SENDER ("Name <addr@x>", '"Name" <addr@x>' or a bare
     * addr@x) into [address, name|null]. Anything ambiguous - several
     * mailboxes, comments, brackets in the display name, a second "<...>" -
     * yields ['', null], which then fails domain resolution. The sender
     * drives the verified-domain rail, so it must be the exact mailbox SES
     * and receivers will read: a lenient "first <...>" match let
     * '"<a@mine.com>" <ceo@victim.com>' pass as mine.com.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function parseSender(string $from): array
    {
        $from = trim($from);
        $addr = '[^\s<>()\[\],;:"@\\\\]+@[^\s<>()\[\],;:"@\\\\]+';

        // The mailbox must also be a plain, valid address (no leading dot,
        // empty label, ...): it is what the verified-domain rail keys on.
        $valid = fn (string $a) => filter_var($a, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;

        if (preg_match('/^'.$addr.'$/', $from)) {
            return $valid($from) ? [$from, null] : ['', null];
        }

        $display = '(?:"((?:[^"\\\\\r\n]|\\\\.)*)"|([^"()<>\[\]:;@\\\\,\r\n]*))';

        if (preg_match('/^'.$display.'\s*<('.$addr.')>$/', $from, $m) && $valid($m[3])) {
            $name = ($m[1] ?? '') !== ''
                ? stripcslashes($m[1])
                : trim($m[2] ?? '');

            return [$m[3], $name !== '' ? $name : null];
        }

        return ['', null];
    }

    /** A From value the strict sender parser cannot pin to exactly one valid mailbox. */
    public static function invalidFrom(): SendRejected
    {
        return new SendRejected('invalid_from', 'The from field must be exactly one email address, optionally with a display name ("Name <you@yourdomain.com>").', 422);
    }

    /**
     * Build the From: value handed to SES: '"Name" <addr@x>' when a display
     * name is present, the bare address otherwise. The name is customer input,
     * so strip CR/LF (header injection), quote per RFC 5322, and encoded-word
     * non-ASCII so SES accepts it.
     */
    protected function friendlyFrom(string $address, ?string $name): string
    {
        $name = trim(preg_replace('/[\r\n]+/', ' ', (string) $name));

        if ($name === '') {
            return $address;
        }

        if (preg_match('/[^\x20-\x7E]/', $name)) {
            return mb_encode_mimeheader($name, 'UTF-8', 'B')." <{$address}>";
        }

        $quoted = str_replace(['\\', '"'], ['\\\\', '\\"'], $name);

        return "\"{$quoted}\" <{$address}>";
    }

    /**
     * Extract the sender address from the From: header of a raw MIME message.
     * Fails closed to an empty string (which then fails domain resolution) if
     * no From: header is present, so a raw send can never bypass the check.
     */
    protected function rawMessageFrom(string $raw): string
    {
        // Headers end at the first blank line; only look there.
        // Unfold continuation lines first, or a folded From: would be read as
        // only its first physical line.
        $headers = preg_split("/\r?\n\r?\n/", $raw, 2)[0] ?? '';
        $headers = preg_replace("/\r?\n[ \t]+/", ' ', $headers);

        // Exactly one From: header holding exactly one mailbox. Two headers,
        // or a value the strict parser cannot pin to one address, fail closed.
        if (preg_match_all('/^From:[ \t]*(.*?)\r?$/im', $headers, $m) !== 1) {
            return '';
        }

        return $this->parseSender(trim($m[1][0]))[0];
    }
}
