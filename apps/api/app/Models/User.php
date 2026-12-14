<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Contracts\QuotaPolicy;
use App\Mail\PasswordResetMail;
use App\Services\EmailBans;
use App\Services\PlatformMailer;
use App\Support\EmailDomain;
use App\Support\NotificationCatalog;
use App\Support\SesRegions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    // Only genuinely self-serviceable fields are mass-assignable. Operator-only
    // columns (plan, limits, pause state, billing anchor) and is_superadmin are
    // deliberately excluded and set exclusively via forceFill(), so no
    // customer-facing payload can ever escalate them.
    protected $fillable = [
        'name',
        'email',
        'password',
        'google_id',
        'github_id',
        'avatar',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Belt and braces: PresentsUser is an allow-list, but this protects
        // any future ->toJson() on the model.
        'two_factor_secret',
        'two_factor_recovery_codes',
        'email_verification_code',
    ];

    /**
     * Free-beta defaults: 100/day burst cap + 5,000/month. The daily cap is the
     * primary abuse rail. Enforced app-side so they hold regardless of DB driver.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'plan' => 'free',
        'daily_limit' => 100,
        'monthly_limit' => 5000,
        'domain_limit' => 1,
        'seat_limit' => 1,
        'webhook_limit' => 1,
        'is_paused' => false,
        'wallet_balance_cents' => 0,
        'auto_renew' => false,
        'contact_limit' => 1000,
        'marketing_plan' => 'free',
        'allow_email_overage' => false,
        // Pay-as-you-go stops at this % of the monthly quota (Resend's 400% default).
        'overage_cap_percent' => 400,
        // Set when an operator hand-edits limits; plan edits skip these rows.
        'limits_overridden' => false,
        'marketing_limits_overridden' => false,
        // Critical alerts on, newsletter off. Restated app-side because SQLite
        // rebuilds the table on ALTER and has dropped column defaults before.
        'notify_operational' => true,
        'notify_usage_digest' => true,
        'notify_policy_updates' => true,
        'notify_product_news' => false,
        // Display only - see the migration's note and displayTimezone() below.
        'timezone' => 'Asia/Kuala_Lumpur',
        'time_format' => '12',
        'email_verification_attempts' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'signup_attribution' => 'array',
            'email_verification_sent_at' => 'datetime',
            'email_verification_attempts' => 'integer',
            'password' => 'hashed',
            'is_paused' => 'boolean',
            'paused_at' => 'datetime',
            'paused_details' => 'array',
            'brand_exempt' => 'boolean',
            'is_superadmin' => 'boolean',
            'daily_limit' => 'integer',
            'monthly_limit' => 'integer',
            'domain_limit' => 'integer',
            'seat_limit' => 'integer',
            'webhook_limit' => 'integer',
            'contact_limit' => 'integer',
            'wallet_balance_cents' => 'integer',
            'auto_renew' => 'boolean',
            'allow_email_overage' => 'boolean',
            'limits_overridden' => 'boolean',
            'marketing_limits_overridden' => 'boolean',
            'notify_operational' => 'boolean',
            'notify_usage_digest' => 'boolean',
            'notify_product_news' => 'boolean',
            'notify_policy_updates' => 'boolean',
            'time_format' => 'string',
            // APP_KEY must never be rotated after 2FA ships: rotating it makes
            // every secret and recovery code undecryptable, locking each 2FA
            // user out with no path back but the CLI.
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'newsletter_consent_at' => 'datetime',
            'newsletter_unsubscribed_at' => 'datetime',
            'billing_anchor_at' => 'datetime',
            'plan_expires_at' => 'datetime',
            'plan_cancelled_at' => 'datetime',
            'marketing_plan_cancelled_at' => 'datetime',
            'last_renewal_reminder_at' => 'datetime',
            'marketing_plan_expires_at' => 'datetime',
            'marketing_last_renewal_reminder_at' => 'datetime',
            'ses_tenant_at' => 'datetime',
            'purged_at' => 'datetime',
            'suspended_at' => 'datetime',
            'suspended_details' => 'array',
            'probation_daily_limit' => 'integer',
            'probation_until' => 'datetime',
            'custom_monthly_limit' => 'integer',
            'custom_limit_reached_at' => 'datetime',
            'overage_cap_percent' => 'integer',
            'held_at' => 'datetime',
            'risk_cleared_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // The one place these are derived, so register, social signup and the
        // purge (which scrubs the address and so frees it) cannot disagree.
        static::saving(function (User $user) {
            if ($user->isDirty('email')) {
                $user->email_canonical = EmailBans::normalize((string) $user->email);
                $user->email_domain = EmailDomain::registrable((string) $user->email);
            }
        });

        static::creating(function (User $user) {
            // Minted for everyone, not just opted-in users: the token is how a
            // recipient reaches their preferences page, and a user who opts in
            // later must not need a backfill to get an unsubscribe link.
            $user->newsletter_unsubscribe_token ??= 'usr_'.Str::random(40);

            // New signups take the instance's starting limits (QuotaPolicy:
            // config/quota.php on a self-hosted install, the free plan in
            // Cloud); $attributes above is only the fallback. Values a caller
            // set explicitly (factories, tests) are dirty and left alone.
            foreach (app(QuotaPolicy::class)->signupLimits($user) as $column => $value) {
                if (! $user->isDirty($column)) {
                    $user->setAttribute($column, $value);
                }
            }
        });
    }

    /**
     * Category-level preference lookup for a notification event key.
     *
     * Events flagged `always` in config/notifications.php - billing, legal,
     * security, account-paused - never reach this method: PlatformMailer
     * short-circuits them, so no preference can suppress mail we are obliged
     * to send.
     */
    public function wantsNotification(string $eventKey): bool
    {
        return match (NotificationCatalog::categoryOf($eventKey)) {
            'operational' => (bool) $this->notify_operational,
            'usage_digest' => (bool) $this->notify_usage_digest,
            'product_news' => (bool) $this->notify_product_news,
            'policy_updates' => (bool) $this->notify_policy_updates,
            // Not suppressible by design - there is deliberately no column.
            'security' => true,
        };
    }

    /**
     * Password-reset mail goes through PlatformMailer like everything else,
     * not the framework notification - the "only PlatformMailer touches
     * Mail::to" rail is test-enforced, and the catalogue key makes the mail
     * un-suppressible.
     */
    public function sendPasswordResetNotification($token): void
    {
        app(PlatformMailer::class)->send(
            $this,
            'security.password_reset',
            new PasswordResetMail($this, (string) $token),
        );
    }

    /**
     * Signed, one-day link that marks this address verified. The hash binds
     * the link to the address at the time it was issued, so a link mailed to
     * one address can never verify a later one.
     */
    public function emailVerificationUrl(): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addDay(), [
            'id' => $this->id,
            'hash' => sha1((string) $this->email),
        ]);
    }

    /** Whether 2FA is enrolled AND confirmed - a bare secret gates nothing. */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * The zone this user's DAILY quota resets in (users.quota_timezone,
     * locked once set), else the app timezone. Feeds QuotaCounter::dayKey()
     * only - the monthly period, billing and stats stay on the app timezone.
     */
    public function quotaTimezone(): string
    {
        return $this->quota_timezone ?: config('app.timezone');
    }

    /**
     * The zone this user's dates are RENDERED in.
     *
     * Display only. Never use this for a query, a period key, or a now()
     * comparison - quota, billing and the superadmin stats all run on
     * config('app.timezone') and must keep doing so. (The daily quota reset
     * is quotaTimezone(), a separate locked column.)
     */
    public function displayTimezone(): string
    {
        return $this->timezone ?: config('app.timezone');
    }

    /** Format a timestamp for this user, in their zone. Display only. */
    public function formatForUser(?\DateTimeInterface $at, string $format = 'd/m/Y'): string
    {
        return $at
            ? Carbon::instance($at)->timezone($this->displayTimezone())->format($format)
            : '';
    }

    /**
     * A scrubbed tombstone left behind by AccountPurger: the account is gone,
     * but the row survives to anchor payments whose invoices must be retained.
     * Nothing may ever authenticate as one.
     */
    public function isPurged(): bool
    {
        return $this->purged_at !== null;
    }

    /**
     * This user's SES tenant name (per-customer reputation isolation).
     * Deterministic so no column is needed; ses_tenant_at (system-set via
     * forceFill, deliberately not fillable) records whether it exists in SES.
     */
    public function sesTenantName(): string
    {
        return 'user-'.$this->id;
    }

    /**
     * The SES suppression list this user's bounces belong on: the tenant's
     * own list once SES confirmed it runs one (ses_suppression_scope =
     * TENANT, stamped by TenantProvisioner), else null = the shared
     * account-level list. The ONE expression every suppress/unsuppress
     * caller uses - a suppression is about the user, never a domain.
     */
    public function sesSuppressionTenant(?string $region = null): ?string
    {
        return $this->sesStamps($region)['suppression_scope'] === 'TENANT' ? $this->sesTenantName() : null;
    }

    /** Tenant stamps for non-default SES regions (the default's live on this row). */
    public function sesRegionStamps(): HasMany
    {
        return $this->hasMany(UserSesRegion::class);
    }

    /**
     * This user's tenant stamps in $region: whether the tenant exists there,
     * which configuration set it has associated, and its suppression scope.
     * SES tenants are regional, so every check that used to read the
     * ses_* columns goes through here with the domain's region.
     *
     * @return array{tenant_at: ?Carbon, config_set: ?string, suppression_scope: ?string}
     */
    public function sesStamps(?string $region = null): array
    {
        $region ??= SesRegions::default();

        if ($region === SesRegions::default()) {
            return [
                'tenant_at' => $this->ses_tenant_at,
                'config_set' => $this->ses_config_set,
                'suppression_scope' => $this->ses_suppression_scope,
            ];
        }

        $row = $this->sesRegionStamps->firstWhere('region', $region);

        return [
            'tenant_at' => $row?->tenant_at,
            'config_set' => $row?->config_set,
            'suppression_scope' => $row?->suppression_scope,
        ];
    }

    /**
     * Write tenant stamps for $region (keys: tenant_at, config_set,
     * suppression_scope). System-set, never mass-assignable from a request.
     *
     * @param  array<string, mixed>  $stamps
     */
    public function stampSes(?string $region, array $stamps): void
    {
        $region ??= SesRegions::default();

        if ($region === SesRegions::default()) {
            $this->forceFill(collect($stamps)->mapWithKeys(fn ($v, $k) => ['ses_'.$k => $v])->all())->saveQuietly();

            return;
        }

        UserSesRegion::updateOrCreate(['user_id' => $this->id, 'region' => $region], $stamps);
        $this->unsetRelation('sesRegionStamps');
    }

    /** @return array<int, string> Every region this user has an SES tenant in. */
    public function sesTenantRegions(): array
    {
        $regions = $this->ses_tenant_at ? [SesRegions::default()] : [];

        foreach ($this->sesRegionStamps as $row) {
            if ($row->tenant_at && ! in_array($row->region, $regions, true)) {
                $regions[] = $row->region;
            }
        }

        return $regions;
    }

    /** Seats this person holds, on any account. */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'member_user_id');
    }

    /** Seats other people hold on THIS account. */
    public function accountMemberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'account_user_id');
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    public function smtpCredentials(): HasMany
    {
        return $this->hasMany(SmtpCredential::class);
    }

    public function sendLogs(): HasMany
    {
        return $this->hasMany(SendLog::class);
    }

    public function inboundEmails(): HasMany
    {
        return $this->hasMany(InboundEmail::class);
    }

    public function suppressions(): HasMany
    {
        return $this->hasMany(Suppression::class);
    }

    public function restrictions(): HasMany
    {
        return $this->hasMany(AccountRestriction::class);
    }

    /** The open reputation review, if any. A review never blocks sending. */
    public function openReview(): ?AccountRestriction
    {
        return $this->restrictions()
            ->where('type', AccountRestriction::REVIEW)
            ->whereNull('lifted_at')
            ->latest('id')
            ->first();
    }

    public function appeals(): HasMany
    {
        return $this->hasMany(Appeal::class);
    }

    public function webhookEndpoints(): HasMany
    {
        return $this->hasMany(WebhookEndpoint::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function contactGroups(): HasMany
    {
        return $this->hasMany(ContactGroup::class);
    }

    public function broadcasts(): HasMany
    {
        return $this->hasMany(Broadcast::class);
    }

    public function contactSegments(): HasMany
    {
        return $this->hasMany(ContactSegment::class);
    }

    public function automations(): HasMany
    {
        return $this->hasMany(Automation::class);
    }

    public function automationRuns(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    public function eventDefinitions(): HasMany
    {
        return $this->hasMany(EventDefinition::class);
    }

    public function contactEvents(): HasMany
    {
        return $this->hasMany(ContactEvent::class);
    }

    /** MCP uploads (hosted images + temporary attachments). */
    public function uploads(): HasMany
    {
        return $this->hasMany(Upload::class);
    }

    /**
     * Effective limits = max(the account's own limit, any boost the
     * QuotaPolicy puts on top - a promo voucher in Cloud). A boost can only
     * raise limits, never lower them.
     */
    public function effectiveDailyLimit(): int
    {
        $limit = max($this->daily_limit, app(QuotaPolicy::class)->boost($this)['daily']);

        // Probation after an approved appeal is a CEILING: it lowers the cap
        // for a while and no boost can lift it back above that.
        return $this->onProbation() ? min($limit, (int) $this->probation_daily_limit) : $limit;
    }

    /** A reduced daily cap an operator set when approving an appeal, still running. */
    public function onProbation(): bool
    {
        return $this->probation_daily_limit !== null
            && $this->probation_until !== null
            && $this->probation_until->isFuture();
    }

    public function effectiveMonthlyLimit(): int
    {
        return max($this->monthly_limit, app(QuotaPolicy::class)->boost($this)['monthly']);
    }

    /**
     * The instant kill switch: a paused user can send nothing. A suspended
     * account cannot either - suspension is the stronger of the two locks.
     */
    public function isActive(): bool
    {
        return ! $this->is_paused && ! $this->isSuspended();
    }

    /**
     * The attributes every pause writes, so each rail records the same
     * shape: the customer-facing sentence plus the operator-only when / which
     * rail / evidence. Not saved here - callers forceFill + save.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public static function pauseAttributes(string $reason, string $source, array $details = []): array
    {
        return [
            'is_paused' => true,
            'paused_reason' => mb_substr($reason, 0, 255),
            'paused_at' => now(),
            'paused_source' => $source,
            'paused_details' => $details ?: null,
        ];
    }

    /** @return array<string, mixed> */
    public static function unpauseAttributes(): array
    {
        return ['is_paused' => false, 'paused_reason' => null, 'paused_at' => null, 'paused_source' => null, 'paused_details' => null];
    }

    /**
     * The attributes every suspension writes - the twin of pauseAttributes():
     * the customer-facing sentence, the category the code acts on
     * (App\Support\SuspensionCategories) and operator-only evidence. Not
     * saved here - callers forceFill + save.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public static function suspendAttributes(string $reason, string $category, array $details = []): array
    {
        return [
            'suspended_at' => now(),
            'suspended_reason' => mb_substr($reason, 0, 255),
            'suspended_source' => $category,
            'suspended_details' => $details ?: null,
        ];
    }

    /** @return array<string, mixed> */
    public static function unsuspendAttributes(): array
    {
        return ['suspended_at' => null, 'suspended_reason' => null, 'suspended_source' => null, 'suspended_details' => null];
    }

    /**
     * Operator lockout of the whole account (sign-in, dashboard, API, SMTP).
     * Distinct from is_paused, which only stops sending.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /** Waiting for operator approval after signup (Cloud: a burst from one domain). */
    public function isHeld(): bool
    {
        return $this->held_at !== null;
    }

    /**
     * Where this account last signed in from (superadmin user list). Not
     * mass-assignable; never allowed to fail the sign-in it describes.
     */
    public function stampLogin(?string $ip): void
    {
        try {
            $this->forceFill(['last_login_ip' => $ip, 'last_login_at' => now()])->saveQuietly();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The date whose day-of-month anchors the monthly quota period. Falls back
     * to signup date until billing sets an explicit anchor.
     */
    public function billingAnchor(): Carbon
    {
        return $this->billing_anchor_at ?? $this->created_at ?? now();
    }
}
