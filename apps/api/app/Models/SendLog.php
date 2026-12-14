<?php

namespace App\Models;

use App\Support\AccountTime;
use App\Support\SesRegions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SendLog extends Model
{
    /**
     * Statuses of messages SES actually accepted - the denominator for
     * bounce/complaint rates and "total sends". 'rejected' (refused by our
     * rails) and 'failed' (SES errored) never left the building, so counting
     * them would dilute the rates that drive the kill switch.
     */
    public const SENT_STATUSES = ['accepted', 'delayed', 'delivered', 'bounced', 'complained'];

    /**
     * Bounce sub types SES itself excludes from the account bounce-rate
     * metric: the message never left SES (already-suppressed or unvalidated
     * address), so it says nothing about the sender's list quality.
     */
    public const NON_REPUTATION_SUB_TYPES = ['OnAccountSuppressionList', 'EmailValidationSuppressed', 'OnTenantSuppressionList'];

    protected $fillable = [
        'user_id', 'domain_id', 'ses_message_id', 'from_address',
        'to_address', 'subject', 'channel', 'status', 'error',
        'recipients', 'reply_to', 'tags', 'headers', 'attachments', 'bounce_type', 'bounce_sub_type',
        'opened_at', 'clicked_at', 'open_count', 'click_count', 'insights', 'status_reason',
    ];

    // SQLite drops column defaults when it rebuilds a table on ALTER.
    protected $attributes = [
        'open_count' => 0,
        'click_count' => 0,
    ];

    /** What the Reason column says once a message is in transit this long without a final result. */
    public const STALE_HOURS = 48;

    public const STALE_REASON = 'No final result after 48 hours';

    /** SES DeliveryDelay `delayType` -> plain words for the Reason column. */
    public const DELAY_REASONS = [
        'MailboxFull' => 'Recipient inbox full',
        'SpamDetected' => 'Recipient server flagged it as spam, retrying',
        'IPFailure' => 'Recipient server is blocking the sending IP, retrying',
        'RecipientServerError' => 'Recipient server error, retrying',
        'TransientCommunicationFailure' => 'Could not reach the recipient server, retrying',
        'SendingDeferral' => 'Sending deferred, retrying',
        'InternalFailure' => 'Internal delivery error, retrying',
        'BYOIPHostNameLookupUnavailable' => 'Recipient server lookup failed, retrying',
        'General' => 'Temporary delivery problem, retrying',
        'Undetermined' => 'Delayed by the recipient server, retrying',
    ];

    /** "Recipient inbox full (4.2.2)" from a delay type and the recipient's SMTP status code. */
    public static function delayReason(?string $type, ?string $status = null): string
    {
        $label = self::DELAY_REASONS[$type ?? ''] ?? 'Delayed by the recipient server, retrying';
        $status = is_string($status) ? trim($status) : '';

        return mb_substr($status !== '' ? "{$label} ({$status})" : $label, 0, 255);
    }

    protected function casts(): array
    {
        return [
            'recipients' => 'array',   // {to: [], cc: [], bcc: []}
            'reply_to' => 'array',
            'tags' => 'array',         // name => value map (see scopeWithTag)
            'headers' => 'array',      // customer headers only
            'attachments' => 'array',  // [{filename, content_type, size}] - never content
            'insights' => 'array',  // DeliverabilityInsights::snapshot() - never content
            'opened_at' => 'datetime',
            'clicked_at' => 'datetime',
            'open_count' => 'integer',
            'click_count' => 'integer',
        ];
    }

    /**
     * Bounces that count against reputation - what AWS measures. A Transient
     * (soft) bounce is a full mailbox or an expired message, not a bad
     * address. Rows from before 2026-09-07 carry no type and are counted
     * (the conservative direction).
     */
    public function scopeHardBounced($query)
    {
        return $query->where('status', 'bounced')
            ->where(fn ($q) => $q->whereNull('bounce_type')->orWhere('bounce_type', '!=', 'Transient'))
            ->where(fn ($q) => $q->whereNull('bounce_sub_type')->orWhereNotIn('bounce_sub_type', self::NON_REPUTATION_SUB_TYPES));
    }

    public function scopeSent($query)
    {
        return $query->whereIn('status', self::SENT_STATUSES);
    }

    /**
     * Sandbox sends (delivered@sandbox.sendscape.ai and friends) never reach
     * SES. They show in the dashboard like any row, but must not count toward
     * reputation, stats or the usage digest.
     */
    public function scopeNotSandbox($query)
    {
        return $query->where('channel', '!=', 'sandbox');
    }

    /**
     * Sends that went out through $region's SES: the sending domain's region
     * (fixed at creation; deleted domains still count). A row with no domain
     * belongs to the default region - the same rule FinanceReport bills by.
     */
    public function scopeInRegion($query, string $region)
    {
        $domainIds = Domain::withTrashed()->select('id')->where('region', $region);

        return $query->where(fn ($q) => $q->whereIn('domain_id', $domainIds)
            ->when($region === SesRegions::default(), fn ($qq) => $qq->orWhereNull('domain_id')));
    }

    /**
     * Filter by tag. Tags are stored as a name => value MAP rather than the
     * [{name, value}] list the API speaks: a map makes this a plain JSON path
     * that compiles the same on SQLite (json_extract) and Postgres (->>),
     * whereas whereJsonContains on an object element is not portable. $name
     * is validated upstream to ^[A-Za-z0-9_-]{1,256}$ (SES's own tag charset),
     * which is what makes interpolating it into the path safe.
     */
    public function scopeWithTag($query, string $name, ?string $value = null)
    {
        return $value === null
            ? $query->whereJsonContainsKey("tags->{$name}")
            : $query->where("tags->{$name}", $value);
    }

    /**
     * The one public shape: GET /v1/emails/{id}, GET /v1/emails, and the
     * `data` object of every email.* webhook payload. Never user_id or
     * domain_id, never attachment content.
     *
     * @return array<string, mixed>
     */
    public function presentPublic(): array
    {
        $recipients = $this->recipients ?? [];

        return [
            'id' => $this->id,
            'message_id' => $this->ses_message_id,
            'from' => $this->from_address,
            // Rows written before the recipients column carry only to_address.
            'to' => array_values($recipients['to'] ?? ($this->to_address !== '' ? [$this->to_address] : [])),
            'cc' => array_values($recipients['cc'] ?? []),
            'bcc' => array_values($recipients['bcc'] ?? []),
            'reply_to' => array_values($this->reply_to ?? []),
            'subject' => $this->subject,
            'tags' => collect($this->tags ?? [])
                ->map(fn ($value, $name) => ['name' => (string) $name, 'value' => (string) $value])
                ->values()
                ->all(),
            // 'sending' is the seconds-long in-flight claim of a deferred
            // send (SendCore::deliverDeferred); the public enum keeps it
            // 'queued' until the provider has answered.
            'status' => $this->status === 'sending' ? 'queued' : $this->status,
            'error' => $this->error,
            'channel' => $this->channel,
            // In the account owner's timezone (AccountTime), like every
            // timestamp in this public shape.
            'created_at' => AccountTime::iso($this->created_at, $this->user_id),
            // Every status transition is a per-row update, so updated_at is
            // the last event; it equals created_at for a row that never moved.
            'last_event_at' => AccountTime::iso($this->updated_at, $this->user_id),
            // Added 2026-09-10 with configuration-set events. Engagement is
            // only ever non-zero for domains with tracking switched on.
            'bounce_type' => $this->bounce_type,
            'opened_at' => AccountTime::iso($this->opened_at, $this->user_id),
            'clicked_at' => AccountTime::iso($this->clicked_at, $this->user_id),
            'open_count' => (int) $this->open_count,
            'click_count' => (int) $this->click_count,
        ];
    }

    /**
     * Dashboard status-tab filter. The "failed" tab covers both flavors of
     * not-sent: 'failed' (SES errored) and 'rejected' (refused by our rails);
     * "accepted" covers every flavor of in-transit: 'accepted', 'delayed'
     * (SES is retrying after a temporary refusal) and 'queued' (accepted by
     * us, waiting for room under the region's SES limits - RegionThrottle),
     * plus 'sending' (a queued message being handed to the provider now).
     * 'sending' is NOT in SENT_STATUSES: it counts toward no rate.
     */
    public function scopeStatusFilter($query, string $status)
    {
        return match ($status) {
            'failed' => $query->whereIn('status', ['failed', 'rejected']),
            'accepted' => $query->whereIn('status', ['accepted', 'delayed', 'queued', 'sending']),
            // presentPublic() reports 'sending' as 'queued'; filter the same way.
            'queued' => $query->whereIn('status', ['queued', 'sending']),
            default => $query->where('status', $status),
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /** The handled SES events for this message, oldest first. */
    public function events(): HasMany
    {
        return $this->hasMany(SendLogEvent::class)->orderBy('occurred_at')->orderBy('id');
    }
}
