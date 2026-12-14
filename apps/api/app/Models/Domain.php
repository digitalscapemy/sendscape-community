<?php

namespace App\Models;

use App\Mail\Transport\SmtpTransport;
use App\Services\TrackingDomains;
use App\Support\SesRegions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Domain extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id', 'domain', 'dkim_tokens', 'mail_from_domain',
        'verification_status', 'dkim_status', 'mail_from_status',
        'ses_notifications_at', 'ses_tenant_at', 'verified_at',
        'sending_enabled', 'last_checked_at', 'track_opens', 'track_clicks',
        'bimi_logo_svg', 'bimi_logo_token', 'bimi_vmc_url',
        'region', 'tracking_subdomain', 'tracking_status', 'ses_config_set',
        'inbound_enabled', 'inbound_status', 'inbound_checked_at', 'inbound_dkim_tokens',
        'inbound_identity_verified', 'inbound_foreign_mx', 'inbound_mode', 'inbound_addresses',
        'inbound_endpoint_ids',
    ];

    protected $hidden = ['bimi_logo_svg'];

    // SQLite drops column defaults when it rebuilds a table on ALTER.
    protected $attributes = [
        'track_opens' => false,
        'track_clicks' => false,
        'inbound_enabled' => false,
        'inbound_identity_verified' => false,
        'inbound_mode' => 'catch_all',
    ];

    protected static function booted(): void
    {
        // The column default is the region at migration time; a row built in
        // memory (or under a changed SES_REGION) still needs one.
        static::creating(function (Domain $domain) {
            $domain->region ??= SesRegions::default();
            // Proof of DNS control when another account adds the same name
            // (App\Support\DomainOwnership).
            $domain->ownership_token ??= bin2hex(random_bytes(16));
        });
    }

    protected function casts(): array
    {
        return [
            'dkim_tokens' => 'array',
            'ses_notifications_at' => 'datetime',
            'ses_tenant_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'auto_delete_at' => 'datetime',
            'ses_released_at' => 'datetime',
            'sending_enabled' => 'boolean',
            'track_opens' => 'boolean',
            'track_clicks' => 'boolean',
            'inbound_enabled' => 'boolean',
            'inbound_checked_at' => 'datetime',
            'inbound_dkim_tokens' => 'array',
            'inbound_identity_verified' => 'boolean',
            'inbound_foreign_mx' => 'array',
            'inbound_addresses' => 'array',
            'inbound_endpoint_ids' => 'array',
            'disabled_at' => 'datetime',
            'disabled_details' => 'array',
            'reenabled_at' => 'datetime',
            'fast_lane_at' => 'datetime',
        ];
    }

    /** Sending stopped on this domain's own rates (DomainHealth, Mailgun's model). */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inboundEmails(): HasMany
    {
        return $this->hasMany(InboundEmail::class);
    }

    public function isVerified(): bool
    {
        return $this->verification_status === 'verified';
    }

    /**
     * Public HTTPS URL of the hosted BIMI logo, null when none is uploaded.
     */
    public function bimiLogoUrl(): ?string
    {
        return $this->bimi_logo_token
            ? rtrim(config('app.url'), '/').'/api/bimi/'.$this->bimi_logo_token.'.svg'
            : null;
    }

    /**
     * The MAIL FROM domain this row should be using. Falls back to computing
     * from config for legacy rows where the column was never populated.
     */
    public function expectedMailFromDomain(): string
    {
        return $this->mail_from_domain
            ?: config('services.ses.mail_from_subdomain').'.'.$this->domain;
    }

    /**
     * The DNS records to display to the customer: the DKIM CNAMEs derived from
     * the SES tokens, plus the MX + SPF TXT pair on the MAIL FROM subdomain
     * that makes inboxes show the customer's domain as "mailed-by" (its MX is
     * the domain's own SES region), plus the click-tracking CNAME when set.
     *
     * @return array<int, array{name: string, type: string, value: string, priority?: int}>
     */
    public function dnsRecords(): array
    {
        if (config('mail_transport.driver') === 'smtp') {
            return $this->smtpDnsRecords();
        }

        $region = $this->region ?: SesRegions::default();

        $records = [];
        foreach ((array) $this->dkim_tokens as $token) {
            $records[] = [
                'name' => "{$token}._domainkey.{$this->domain}",
                'type' => 'CNAME',
                'value' => $token.'.'.SesRegions::dkimDomain($region),
            ];
        }

        if ($this->mail_from_domain) {
            $records[] = [
                'name' => $this->mail_from_domain,
                'type' => 'MX',
                'value' => 'feedback-smtp.'.$region.'.amazonses.com',
                'priority' => 10,
            ];
            $records[] = [
                'name' => $this->mail_from_domain,
                'type' => 'TXT',
                'value' => 'v=spf1 include:amazonses.com ~all',
            ];
        }

        if ($host = TrackingDomains::host($this)) {
            $records[] = [
                'name' => $host,
                'type' => 'CNAME',
                'value' => TrackingDomains::target($region),
            ];
        }

        return $records;
    }

    /**
     * The SMTP driver's records: the DKIM TXT with the key Sendscape signs
     * with (also the ownership proof), plus the relay's SPF mechanism when
     * the operator configured one. Empty until the identity exists.
     *
     * @return array<int, array{name: string, type: string, value: string}>
     */
    protected function smtpDnsRecords(): array
    {
        $identity = SmtpTransport::identity($this->domain);
        if (! $identity) {
            return [];
        }

        $records = [[
            'name' => $identity->dkimHost(),
            'type' => 'TXT',
            'value' => $identity->dkimRecord(),
        ]];

        if ($spf = trim((string) config('mail_transport.smtp.spf'))) {
            $records[] = [
                'name' => $this->domain,
                'type' => 'TXT',
                'value' => "v=spf1 {$spf} ~all",
            ];
        }

        return $records;
    }

    /**
     * The records receiving needs: the root MX pointing at the inbound
     * region, plus - only when the domain sends from another region - the
     * DKIM CNAMEs that verify the identity SES holds in the inbound region.
     * Kept OUT of dnsRecords() (Domain Connect and the sending sections read
     * that list); served as `inbound.records` instead.
     *
     * @return array<int, array{name: string, type: string, value: string, priority?: int, purpose: string}>
     */
    public function inboundDnsRecords(): array
    {
        if (! $this->inbound_enabled) {
            return [];
        }

        $records = [[
            'name' => $this->domain,
            'type' => 'MX',
            'value' => self::inboundMxHost(),
            'priority' => 10,
            'purpose' => 'inbound',
        ]];

        foreach ((array) $this->inbound_dkim_tokens as $token) {
            $records[] = [
                'name' => "{$token}._domainkey.{$this->domain}",
                'type' => 'CNAME',
                'value' => $token.'.'.SesRegions::dkimDomain(self::inboundRegion()),
                'purpose' => 'inbound',
            ];
        }

        return $records;
    }

    /** The region every domain receives through (config services.ses.inbound.region). */
    public static function inboundRegion(): string
    {
        return (string) config('services.ses.inbound.region', 'us-east-1');
    }

    public static function inboundMxHost(): string
    {
        return 'inbound-smtp.'.self::inboundRegion().'.amazonaws.com';
    }

    /** Whether receiving needs a second SES identity (sending lives elsewhere). */
    public function needsInboundIdentity(): bool
    {
        return ($this->region ?: SesRegions::default()) !== self::inboundRegion();
    }

    /** Receiving is live: enabled, MX in place, identity verified in the inbound region. */
    public function isReceiving(): bool
    {
        return $this->inbound_enabled && $this->inbound_status === 'verified';
    }

    /**
     * Whether this domain accepts mail for $address (already lowercased and
     * on this domain). catch_all takes everything; addresses mode takes the
     * listed local parts, where `*` is a wildcard (`*+orders`, `team-*`).
     */
    public function acceptsInboundAddress(string $address): bool
    {
        if ($this->inbound_mode !== 'addresses') {
            return true;
        }

        $local = strtolower(strstr($address, '@', true) ?: $address);

        foreach ((array) $this->inbound_addresses as $pattern) {
            $pattern = strtolower((string) $pattern);
            $pattern = str_contains($pattern, '@') ? strstr($pattern, '@', true) : $pattern;

            $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/';

            if ($pattern !== '' && preg_match($regex, $local)) {
                return true;
            }
        }

        return false;
    }
}
