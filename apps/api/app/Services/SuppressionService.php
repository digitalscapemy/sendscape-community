<?php

namespace App\Services;

use App\Mail\AccountUnderReview;
use App\Mail\ReputationWarning;
use App\Mail\Transport\MailTransport;
use App\Models\AccountRestriction;
use App\Models\BroadcastRecipient;
use App\Models\Contact;
use App\Models\SecurityEvent;
use App\Models\SendLog;
use App\Models\SendLogEvent;
use App\Models\Suppression;
use App\Models\User;
use App\Support\SesRegions;
use App\Support\SuspensionCategories;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Handles bounce/complaint outcomes: suppress the address, update the send log,
 * and watch each customer's complaint/bounce rate so we catch a bad actor
 * before AWS suspends the shared account.
 */
class SuppressionService
{
    // The published limits (Resend's, 2026-11-16). Crossing one opens a
    // REVIEW - sending continues and a person decides - never a pause.
    public const BOUNCE_RATE_LIMIT = 0.04;

    public const COMPLAINT_RATE_LIMIT = 0.0008;

    // AWS's own limits: the automatic pause backstop, and only once the rate
    // rests on PAUSE_MIN_VOLUME sends. Below ~1,000 sends one or two spam
    // clicks swing the rate past 0.1%, which is noise, not a verdict.
    public const PAUSE_BOUNCE_RATE_LIMIT = 0.05;

    public const PAUSE_COMPLAINT_RATE_LIMIT = 0.001;

    public const PAUSE_MIN_VOLUME = 1000;

    // ...except when complaints are so far over the limit that waiting for
    // 1,000 sends would cost the platform ~10+ more complaints: at least
    // SEVERE_MIN_COMPLAINTS and a rate of SEVERE_COMPLAINT_RATE or more pause
    // at any volume past the normal evidence floors (30 in the window, 50
    // lifetime). Two spam clicks on ~130 sends stays a review.
    public const SEVERE_COMPLAINT_RATE = 0.01;

    public const SEVERE_MIN_COMPLAINTS = 5;

    // Only start evaluating rates once a user has meaningful volume.
    public const MIN_VOLUME_FOR_RATE = 50;

    // A single spam click is not a trend: every complaint rule (review or
    // pause) needs at least two.
    public const MIN_COMPLAINTS_TO_PAUSE = 2;

    // Same idea for bounces: two typos are not a list problem.
    public const MIN_BOUNCES = 3;

    // Rolling window on top of the lifetime rate (2026-11-10). A lifetime
    // rate lets a fresh phishing burst out before it moves, and lets an old
    // account with a clean history blast for days. The window reacts within
    // hours; the floors keep a small customer's two typos from pausing them.
    public const WINDOW_HOURS = 24;

    public const WINDOW_MIN_VOLUME = 30;

    // Kept for older callers; MIN_BOUNCES is the one the rules read.
    public const WINDOW_MIN_BOUNCES = self::MIN_BOUNCES;

    public function __construct(protected MailTransport $ses) {}

    /**
     * Lift $address off the SES suppression lists $user's sends consult -
     * the user's tenant list (or the shared account list) in EVERY region the
     * user has a tenant in, the default region when there is none. True only
     * when every region agreed. Regions are paced because the suppression API
     * is throttled to about one request a second.
     *
     * The SHARED account list is only touched when $allowAccountList is set
     * (operator tools). A customer whose region has no tenant-scoped list -
     * every brand-new account until its first domain verifies - could
     * otherwise add a manual suppression for any address and delete it again,
     * stripping that address off the list that still protects Sendscape's own
     * mail and every send without a tenant.
     */
    public function unsuppressEverywhere(?User $user, string $address, bool $allowAccountList = false): bool
    {
        $regions = $user?->sesTenantRegions() ?: [SesRegions::default()];

        $ok = true;
        $called = 0;
        foreach ($regions as $region) {
            $tenant = $user?->sesSuppressionTenant($region);
            if ($tenant === null && $user !== null && ! $allowAccountList) {
                continue;
            }
            if ($called++ > 0) {
                usleep(1_100_000);
            }
            $ok = $this->ses->forRegion($region)->unsuppress($address, $tenant) && $ok;
        }

        return $ok;
    }

    /**
     * Record a bounce or complaint for an address, suppress it, and re-evaluate
     * the owning user's reputation.
     *
     * @param  array{type?: ?string, subtype?: ?string, timestamp?: ?string, feedback_type?: ?string}  $event  Bounce/complaint detail from SES, for the webhook payload.
     */
    public function record(string $address, string $reason, ?string $messageId = null, ?string $detail = null, array $event = []): void
    {
        $address = strtolower(trim($address));
        $log = $messageId ? SendLog::where('ses_message_id', $messageId)->first() : null;
        $user = $log?->user;

        // A Transient bounce is SES giving up after retries on a full mailbox,
        // an expired message or a size/content refusal - the ADDRESS is fine.
        // Suppressing it blocks a real person forever (37 of the first 59
        // production suppressions were Gmail "inbox full"). So: the message
        // is marked bounced and the webhook fires, but no suppression row, no
        // SES account-level entry, and no reputation impact - the rule AWS
        // applies to its own bounce-rate metric. An unknown type (legacy or
        // malformed payload) is treated as permanent, the safe direction.
        $bounceType = $reason === 'bounce' ? ($event['type'] ?? null) : null;
        $soft = $bounceType === 'Transient';

        $suppression = null;
        if (! $soft) {
            // Suppress per-user (or account-wide if we can't attribute it).
            $existing = Suppression::where('user_id', $user?->id)->where('address', $address)->first();
            $keepComplaint = $existing?->reason === 'complaint' && $reason !== 'complaint';

            $suppression = $keepComplaint ? $existing : Suppression::updateOrCreate(
                ['user_id' => $user?->id, 'address' => $address],
                ['reason' => $reason, 'detail' => $detail],
            );

            // Belt and braces: also tell SES to stop trying - on this user's
            // own tenant list once it has one, else the shared account list.
            // Skipped when SES itself refused the send because the address
            // was already on a list (On*SuppressionList): the entry exists,
            // and the suppression API is throttled.
            if (! in_array($event['subtype'] ?? null, ['OnAccountSuppressionList', 'OnTenantSuppressionList'], true)) {
                // Lists are regional: the entry goes where the message was sent.
                $region = $log?->domain?->region;
                $this->ses->forRegion($region)->suppress($address, $reason, $user?->sesSuppressionTenant($region));
            }
        }

        if ($log) {
            // One message can reach up to 50 recipients and SES reports each
            // separately, so a later, milder event must never overwrite an
            // earlier, worse one: a complaint followed by someone else's soft
            // bounce used to leave the row 'bounced/Transient', and the
            // kill switch then counted neither.
            $next = $reason === 'complaint'
                ? ['status' => 'complained', 'bounce_type' => $log->bounce_type, 'bounce_sub_type' => $log->bounce_sub_type]
                : ['status' => 'bounced', 'bounce_type' => $bounceType, 'bounce_sub_type' => $event['subtype'] ?? null];

            if (self::severity($next) >= self::severity($log->only(['status', 'bounce_type', 'bounce_sub_type']))) {
                $log->update($reason === 'complaint' ? ['status' => 'complained'] : $next);
            }

            // Timeline row, keyed on the recipient rather than the timestamp:
            // the identity notification and the configuration-set event for
            // the same bounce carry different timestamps.
            SendLogEvent::record(
                $log,
                $reason === 'complaint' ? 'complained' : 'bounced',
                $address,
                $address,
                $reason === 'complaint'
                    ? array_filter(['feedback_type' => $event['feedback_type'] ?? $detail])
                    : array_filter(['type' => $bounceType, 'sub_type' => $event['subtype'] ?? null, 'diagnostic_code' => $detail], fn ($v) => $v !== null),
                $event['timestamp'] ?? null,
            );

            // A complaint about a broadcast is also an unsubscribe: the
            // recipient clearly doesn't want this list's mail. (Bounces get
            // suppression only - the contact keeps its subscribed state.)
            if ($reason === 'complaint') {
                BroadcastRecipient::where('send_log_id', $log->id)->first()
                    ?->contact?->markUnsubscribed();

                // Automation mail is marketing mail too: same consequence.
                if ($log->channel === 'automation' && $log->user_id) {
                    Contact::where('user_id', $log->user_id)
                        ->where('email', Contact::normalizeEmail((string) $log->to_address))
                        ->first()?->markUnsubscribed();
                }
            }

            if ($user) {
                $timestamp = $event['timestamp'] ?? now()->toIso8601String();
                $type = $reason === 'complaint' ? 'email.complained' : 'email.bounced';
                $extra = $reason === 'complaint'
                    ? ['complaint' => [
                        'feedback_type' => $event['feedback_type'] ?? $detail,
                        'recipient' => $address,
                        'timestamp' => $timestamp,
                    ]]
                    : ['bounce' => [
                        'type' => $event['type'] ?? null,
                        'sub_type' => $event['subtype'] ?? null,
                        'diagnostic_code' => $detail,
                        'recipient' => $address,
                        'timestamp' => $timestamp,
                    ]];

                // Presenter read AFTER the status update so status/last_event_at are current.
                app(WebhookDispatcher::class)->emit($type, $user, $log->presentPublic() + $extra, "{$type}:{$log->id}:{$address}");
            }
        }

        if ($user) {
            // updateOrCreate that hit an existing row is not a creation.
            if ($suppression?->wasRecentlyCreated) {
                app(WebhookDispatcher::class)->emit('suppression.created', $user, $suppression->presentPublic(), "suppression.created:{$suppression->id}");
            }

            // The sending domain first (Mailgun's model: one bad list stops
            // its own domain), then the account-wide rules.
            if (! $soft && $log?->domain) {
                app(DomainHealth::class)->evaluate($log->domain);
            }

            $this->evaluateReputation($user);
        }
    }

    /**
     * How bad a send log's outcome is, for "never move down": complaint >
     * hard bounce > bounce that does not count for reputation (already on a
     * suppression list) > soft bounce > anything else. Mirrors what
     * SendLog::scopeHardBounced and the complaint rate count.
     *
     * @param  array{status?: ?string, bounce_type?: ?string, bounce_sub_type?: ?string}  $row
     */
    public static function severity(array $row): int
    {
        return match (true) {
            ($row['status'] ?? null) === 'complained' => 4,
            ($row['status'] ?? null) !== 'bounced' => 0,
            ($row['bounce_type'] ?? null) === 'Transient' => 1,
            in_array($row['bounce_sub_type'] ?? null, SendLog::NON_REPUTATION_SUB_TYPES, true) => 2,
            default => 3,
        };
    }

    /**
     * Rows in hand (this was a blind mass update): each transition is an
     * event. One email.delivered per message - the first Delivery
     * notification flips the row, later per-recipient ones find no
     * `accepted` row and are no-ops.
     *
     * @param  array{timestamp?: ?string, smtp_response?: ?string, recipients?: array<int, string>}  $delivery
     */
    public function markDelivered(?string $messageId, array $delivery = []): void
    {
        if (! $messageId) {
            return;
        }

        // A message SES is retrying (delayed) delivers in the end just as an
        // accepted one does; never regress delivered/bounced/complained.
        $logs = SendLog::where('ses_message_id', $messageId)
            ->whereIn('status', ['accepted', 'delayed'])
            ->get();

        foreach ($logs as $log) {
            $log->update(['status' => 'delivered']);

            SendLogEvent::record($log, 'delivered', 'delivered', $delivery['recipients'][0] ?? null, array_filter([
                'smtp_response' => $delivery['smtp_response'] ?? null,
                'recipients' => array_values($delivery['recipients'] ?? []),
            ]), $delivery['timestamp'] ?? null);

            if ($log->user) {
                app(WebhookDispatcher::class)->emit('email.delivered', $log->user, $log->presentPublic() + [
                    'delivery' => [
                        'timestamp' => $delivery['timestamp'] ?? now()->toIso8601String(),
                        'smtp_response' => $delivery['smtp_response'] ?? null,
                        'recipients' => array_values($delivery['recipients'] ?? []),
                    ],
                ], "email.delivered:{$log->id}");
            }
        }
    }

    /**
     * SES could not deliver yet and is retrying (DeliveryDelay from the
     * configuration set). The row moves accepted -> delayed - the one signal
     * that separates "slow" from "blind" - and every distinct delay event is
     * a timeline row and a webhook; Delivery or Bounce settles it later.
     *
     * @param  array{type?: ?string, timestamp?: ?string, expires_at?: ?string, recipients?: array<int, array{address: string, status?: ?string, diagnostic_code?: ?string}>}  $delay
     */
    public function markDelayed(?string $messageId, array $delay = []): void
    {
        if (! $messageId) {
            return;
        }

        $logs = SendLog::where('ses_message_id', $messageId)
            ->whereIn('status', ['accepted', 'delayed'])
            ->get();

        foreach ($logs as $log) {
            $log->update([
                'status' => 'delayed',
                'status_reason' => SendLog::delayReason($delay['type'] ?? null, $delay['recipients'][0]['status'] ?? null),
            ]);

            $timestamp = $delay['timestamp'] ?? now()->toIso8601String();
            $detail = [
                'type' => $delay['type'] ?? null,
                'expires_at' => $delay['expires_at'] ?? null,
                'recipients' => array_values($delay['recipients'] ?? []),
            ];

            // Same SNS message twice: one timeline row, one webhook.
            if (! SendLogEvent::record($log, 'delayed', $timestamp, $detail['recipients'][0]['address'] ?? null, $detail, $timestamp)) {
                continue;
            }

            if ($log->user) {
                app(WebhookDispatcher::class)->emit('email.delivery_delayed', $log->user, $log->presentPublic() + [
                    'delay' => $detail + ['timestamp' => $timestamp],
                ], "email.delivery_delayed:{$log->id}:{$timestamp}");
            }
        }
    }

    /**
     * Resend's model, in three steps (2026-11-16):
     *
     *  1. warning - half the published limit: an email to the customer.
     *  2. review  - over the published limit (4% bounce / 0.08% complaint)
     *               with enough evidence: an AccountRestriction of type
     *               `review` is opened, the customer and the operator are
     *               told, and SENDING CONTINUES. A person decides.
     *  3. pause   - the automatic kill switch, kept only as a backstop for
     *               when waiting would put SES itself at risk: AWS's own
     *               limits (5% / 0.1%) on at least PAUSE_MIN_VOLUME sends, or
     *               complaints at 1%+ on 5+ complaints at any volume.
     *
     * Before this, two spam clicks on ~130 sends paused an account outright.
     *
     * Only SES-accepted, non-sandbox messages count, and only those created
     * AFTER the last lifted pause/review (evidenceSince): lifting a pause used
     * to leave the same complaints inside the 24h window, so the next SNS
     * event paused the account again for evidence the operator had just
     * reviewed.
     */
    public function evaluateReputation(User $user): void
    {
        if ($user->is_paused) {
            return;
        }

        $since = self::evidenceSince($user);
        $windowSince = self::windowSince($since);

        if ($this->complaintAfterFlag($user, $windowSince)) {
            return;
        }

        $scopes = [
            'window' => $this->reputationCounts($user, $windowSince),
            'lifetime' => $this->reputationCounts($user, $since),
        ];

        foreach ($scopes as $scope => $c) {
            if ($breach = $this->breach($scope, $c, true) ?? $this->severeComplaints($scope, $c) ?? $this->bouncePause($scope, $c)) {
                $this->pause($user, $breach['reason'], 'reputation', $breach['details']);

                return;
            }
        }

        foreach ($scopes as $scope => $c) {
            if ($breach = $this->breach($scope, $c, false)) {
                // Probation (after any resume or an approved appeal): the
                // published limit IS the pause limit, and the pause is a
                // new strike (AutoResume).
                if ($user->onProbation()) {
                    $rule = preg_replace('/_review$/', '', (string) $breach['details']['rule']);
                    $this->pause(
                        $user,
                        str_replace('is over the limit', 'exceeded the probation limit', $breach['reason']),
                        'reputation',
                        ['rule' => $rule, 'probation' => true] + $breach['details'],
                    );

                    return;
                }

                $this->openReview($user, $breach['reason'], $breach['details']);

                return;
            }
        }

        $this->closeRecoveredReview($user);

        $this->warnIfClimbing($user, $scopes);
    }

    /**
     * Start of the evidence the rules may use: when the last pause or review
     * on this account was lifted, or null for the whole history.
     */
    public static function evidenceSince(User $user): ?CarbonInterface
    {
        $at = AccountRestriction::where('user_id', $user->id)
            ->whereIn('type', [AccountRestriction::PAUSE, AccountRestriction::REVIEW])
            ->whereNotNull('lifted_at')
            ->max('lifted_at');

        return $at ? Carbon::parse($at) : null;
    }

    /** The rolling window, cut short by a lift inside it. */
    public static function windowSince(?CarbonInterface $since): CarbonInterface
    {
        $window = now()->subHours(self::WINDOW_HOURS);

        return $since && $since->greaterThan($window) ? $since : $window;
    }

    /** @return array{sent: int, bounces: int, complaints: int} */
    protected function reputationCounts(User $user, ?CarbonInterface $since): array
    {
        $q = fn () => $user->sendLogs()->notSandbox()->when($since, fn ($q) => $q->where('created_at', '>=', $since));

        return [
            'sent' => $q()->sent()->count(),
            'bounces' => $q()->hardBounced()->count(),
            'complaints' => $q()->where('status', 'complained')->count(),
        ];
    }

    /**
     * The first rule $c breaks in $scope, or null. $pause picks the AWS
     * backstop (AWS limits + PAUSE_MIN_VOLUME); otherwise the published
     * limits and the small evidence floors that open a review.
     *
     * @param  array{sent: int, bounces: int, complaints: int}  $c
     * @return array{reason: string, details: array<string, mixed>}|null
     */
    protected function breach(string $scope, array $c, bool $pause): ?array
    {
        $window = $scope === 'window';
        $minVolume = $pause ? self::PAUSE_MIN_VOLUME : ($window ? self::WINDOW_MIN_VOLUME : self::MIN_VOLUME_FOR_RATE);
        if ($c['sent'] < $minVolume) {
            return null;
        }

        $suffix = $pause ? '' : '_review';
        $where = $window ? sprintf(' in the last %d hours', self::WINDOW_HOURS) : '';
        $verb = $pause ? 'exceeded the pause limit' : 'is over the limit';
        $scopeDetails = $window ? ['window_hours' => self::WINDOW_HOURS] : [];

        $limit = $pause ? self::PAUSE_COMPLAINT_RATE_LIMIT : self::COMPLAINT_RATE_LIMIT;
        $rate = $c['complaints'] / $c['sent'];
        if ($c['complaints'] >= self::MIN_COMPLAINTS_TO_PAUSE && $rate > $limit) {
            return [
                'reason' => sprintf('Complaint rate %.2f%%%s %s.', $rate * 100, $where, $verb),
                'details' => ['rule' => "{$scope}_complaint_rate{$suffix}"] + $scopeDetails + [
                    'complaints' => $c['complaints'], 'bounces' => $c['bounces'], 'sent' => $c['sent'],
                    'rate' => round($rate * 100, 2), 'limit' => $limit * 100,
                ],
            ];
        }

        $limit = $pause ? self::PAUSE_BOUNCE_RATE_LIMIT : self::BOUNCE_RATE_LIMIT;
        $rate = $c['bounces'] / $c['sent'];
        if ($c['bounces'] >= self::MIN_BOUNCES && $rate > $limit) {
            return [
                'reason' => sprintf('Bounce rate %.2f%%%s %s.', $rate * 100, $where, $verb),
                'details' => ['rule' => "{$scope}_bounce_rate{$suffix}"] + $scopeDetails + [
                    'bounces' => $c['bounces'], 'complaints' => $c['complaints'], 'sent' => $c['sent'],
                    'rate' => round($rate * 100, 2), 'limit' => $limit * 100,
                ],
            ];
        }

        return null;
    }

    /**
     * The low-volume pause: complaints at SEVERE_COMPLAINT_RATE or more on at
     * least SEVERE_MIN_COMPLAINTS, past the usual review evidence floors.
     *
     * @param  array{sent: int, bounces: int, complaints: int}  $c
     * @return array{reason: string, details: array<string, mixed>}|null
     */
    /**
     * Automatic pause on hard bounces over the 24-hour window (2026-12-05):
     * at AWS's 5% limit with 50+ bounces, or at the severe 20% line with 25+.
     * Window only; the lifetime scope keeps its 1,000-send AWS backstop.
     */
    protected function bouncePause(string $scope, array $c): ?array
    {
        if ($scope !== 'window' || $c['sent'] < self::WINDOW_MIN_VOLUME || $c['bounces'] < 1) {
            return null;
        }

        $rate = $c['bounces'] / $c['sent'];
        $cfg = config('security.bounce_pause');

        $severe = $c['bounces'] >= $cfg['severe_min'] && $rate >= $cfg['severe_rate'];
        $pause = $c['bounces'] >= $cfg['min'] && $rate >= $cfg['rate'];
        if (! $severe && ! $pause) {
            return null;
        }

        $rule = $severe ? 'window_bounce_rate_severe' : 'window_bounce_rate_pause';

        return [
            'reason' => sprintf('Hard bounce rate %.2f%% in the last %d hours is over the limit (%d hard bounces).',
                $rate * 100, self::WINDOW_HOURS, $c['bounces']),
            'details' => ['rule' => $rule, 'window_hours' => self::WINDOW_HOURS]
                + [
                    'complaints' => $c['complaints'], 'bounces' => $c['bounces'], 'sent' => $c['sent'],
                    'rate' => round($rate * 100, 2),
                    'limit' => ($severe ? $cfg['severe_rate'] : $cfg['rate']) * 100,
                ],
        ];
    }

    protected function severeComplaints(string $scope, array $c): ?array
    {
        $window = $scope === 'window';
        if ($c['sent'] < ($window ? self::WINDOW_MIN_VOLUME : self::MIN_VOLUME_FOR_RATE)
            || $c['complaints'] < self::SEVERE_MIN_COMPLAINTS) {
            return null;
        }

        $rate = $c['complaints'] / $c['sent'];
        if ($rate < self::SEVERE_COMPLAINT_RATE) {
            return null;
        }

        return [
            'reason' => sprintf('Complaint rate %.2f%%%s is far over the limit (%d complaints).',
                $rate * 100, $window ? sprintf(' in the last %d hours', self::WINDOW_HOURS) : '', $c['complaints']),
            'details' => ['rule' => "{$scope}_complaint_rate_severe"]
                + ($window ? ['window_hours' => self::WINDOW_HOURS] : []) + [
                    'complaints' => $c['complaints'], 'bounces' => $c['bounces'], 'sent' => $c['sent'],
                    'rate' => round($rate * 100, 2), 'limit' => self::SEVERE_COMPLAINT_RATE * 100,
                ],
        ];
    }

    /**
     * An account the content scanner flagged in the last 7 days gets no
     * benefit of the doubt: ONE complaint in the window pauses it, whatever
     * the volume.
     */
    protected function complaintAfterFlag(User $user, CarbonInterface $windowSince): bool
    {
        $flagged = SecurityEvent::where('user_id', $user->id)->where('event', 'abuse.flagged')
            ->where('created_at', '>=', now()->subDays(7))->exists();
        if (! $flagged) {
            return false;
        }

        $complained = $user->sendLogs()->notSandbox()->where('created_at', '>=', $windowSince)
            ->where('status', 'complained')->latest('id')->value('id');
        if (! $complained) {
            return false;
        }

        $this->pause($user, 'Complaint received on mail our phishing check had flagged.', 'reputation', [
            'rule' => 'complaint_after_flag', 'window_hours' => self::WINDOW_HOURS,
            'complained_send_log_id' => $complained,
        ]);

        return true;
    }

    /**
     * Open a review: sending continues, the customer is told what to fix and
     * the operator (Slack, superadmin Users > Under review) decides whether
     * to pause. Idempotent - at most one open review per account.
     *
     * @param  array<string, mixed>  $details  operator evidence, same shape as a pause's
     */
    public function openReview(User $user, string $reason, array $details): void
    {
        if ($user->is_paused || $user->isPurged()) {
            return;
        }
        if ($user->openReview()) {
            return;
        }

        $review = new AccountRestriction;
        $review->forceFill([
            'user_id' => $user->id,
            'type' => AccountRestriction::REVIEW,
            'source' => 'reputation',
            'reason' => mb_substr($reason, 0, 255),
            'details' => $details,
            'health_snapshot' => rescue(fn () => app(AccountHealth::class)->snapshot($user), null, false),
            'started_at' => now(),
        ])->save();

        Log::warning('Account under review', ['user' => $user->id, 'email' => $user->email, 'reason' => $reason, 'details' => $details]);

        app(PlatformMailer::class)->send($user, 'account.review', new AccountUnderReview($user, $review), 'restriction:'.$review->id);
    }

    /** A reputation review closes itself once no review rule is broken any more. */
    protected function closeRecoveredReview(User $user): void
    {
        AccountRestriction::where('user_id', $user->id)
            ->where('type', AccountRestriction::REVIEW)
            ->where('source', 'reputation')
            ->whereNull('lifted_at')
            ->get()
            // A broadcast bounce-breaker review is about one list, which the
            // account-wide rates can dilute: a person closes it, never this.
            ->reject(fn (AccountRestriction $r) => in_array($r->details['rule'] ?? null, ['broadcast_bounce_rate', 'broadcast_staged'], true))
            ->each(fn (AccountRestriction $r) => $r->forceFill([
                'lifted_at' => now(),
                'lift_reason' => 'Rates back under the limit',
            ])->save());
    }

    /**
     * Tell the customer before a review does. Fires at half the published
     * limit in EITHER scope - the 24-hour window first, so one bad broadcast
     * warns before it pauses, then the history since the last lift - deduped
     * to once a day per metric so a bad afternoon does not become a mail loop,
     * and deliberately AFTER the review/pause branches (those already sent the
     * louder email). Carries the headroom: how many more at that volume would
     * open a review, or pause sending while on probation.
     *
     * @param  array<string, array{sent: int, bounces: int, complaints: int}>  $scopes
     */
    protected function warnIfClimbing(User $user, array $scopes): void
    {
        $factor = (float) config('notifications.reputation_warning_factor', 0.5);

        foreach (['window', 'lifetime'] as $scope) {
            $c = $scopes[$scope] ?? null;
            $min = $scope === 'window' ? self::WINDOW_MIN_VOLUME : self::MIN_VOLUME_FOR_RATE;
            if (! $c || $c['sent'] < $min) {
                continue;
            }

            foreach ([
                ['complaint', $c['complaints'], self::COMPLAINT_RATE_LIMIT, self::MIN_COMPLAINTS_TO_PAUSE],
                ['bounce', $c['bounces'], self::BOUNCE_RATE_LIMIT, self::MIN_BOUNCES],
            ] as [$metric, $count, $limit, $minCount]) {
                $rate = $count / $c['sent'];
                if ($rate <= $limit * $factor) {
                    continue;
                }

                $tripAt = max($minCount, (int) floor($limit * $c['sent']) + 1);

                app(PlatformMailer::class)->send(
                    $user,
                    'reputation.warning',
                    new ReputationWarning(
                        $user, $metric, $rate, $limit,
                        remaining: max(1, $tripAt - $count),
                        window: $scope === 'window' ? sprintf('the last %d hours', self::WINDOW_HOURS) : 'your sending history',
                        probation: $user->onProbation(),
                    ),
                    'rep:'.$metric.':'.now()->toDateString(),
                );

                return;
            }
        }
    }

    /**
     * @param  string  $source  reputation | abuse - which rail paused it (operator-only)
     * @param  array<string, mixed>  $details  operator-only evidence; never mailed
     */
    public function pause(User $user, string $reason, string $source = 'reputation', array $details = []): void
    {
        if ($user->is_paused || $user->isSuspended()) {
            return;
        }

        // A fourth reputation pause inside one streak suspends instead
        // (AutoResume): three chances to fix the list, then a person decides.
        // Not an abuse category, so domains are never blocklisted for it.
        // Only a MILD rule converts: a phishing or severe pause stays a pause
        // that needs an appeal, so an operator can still suspend it under an
        // abuse category (which blocklists the domains).
        if ($source === 'reputation') {
            $strike = AutoResume::strikes($user) + 1;
            if ($strike > AutoResume::MAX_STRIKES && in_array($details['rule'] ?? null, SelfResume::MILD_RULES, true)) {
                $user->forceFill(User::suspendAttributes(
                    'Paused '.$strike.' times within '.AutoResume::CLEAN_DAYS.' days. Last: '.$reason,
                    SuspensionCategories::REPUTATION,
                    $details + ['strike' => $strike],
                ))->save();
                Log::warning('User suspended after repeated reputation pauses', ['user' => $user->id, 'strike' => $strike, 'reason' => $reason, 'details' => $details]);

                return;
            }
            $details += ['strike' => $strike];
        }

        // is_paused/paused_* are operator-only (not mass-assignable).
        $user->forceFill(User::pauseAttributes($reason, $source, $details))->save();
        Log::warning('User auto-paused', ['user' => $user->id, 'source' => $source, 'reason' => $reason, 'details' => $details]);

        // The email (reason, numbers, appeal link) is sent by
        // RestrictionObserver on the is_paused transition - once per pause,
        // and for every rail, not just this one.
    }
}
