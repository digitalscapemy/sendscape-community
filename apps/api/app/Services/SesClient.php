<?php

namespace App\Services;

use App\Mail\Transport\Capability;
use App\Mail\Transport\MailTransport;
use App\Support\SesRegions;
use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around the AWS SESv2 API. All SES access goes through here so
 * region, credentials, and error handling live in one place.
 *
 * This class IS the "ses" MailTransport driver; it offers every capability.
 */
class SesClient implements MailTransport
{
    /**
     * Built on first use (see client()), so a clone for another region via
     * forRegion() never carries the old region's connection, and test fakes
     * (which override __construct) never touch AWS.
     */
    protected ?SesV2Client $client = null;

    /**
     * SES v1 client, created on first use. Identity notification topics are a
     * v1-only API (SESv2 has no equivalent short of configuration sets).
     */
    protected ?\Aws\Ses\SesClient $v1Client = null;

    /** The AWS region this instance talks to; null = the default region. */
    protected ?string $region = null;

    /**
     * Another AWS account's keys (forAccount()); null = the env keys
     * (services.ses.key / secret), i.e. the main account.
     *
     * @var array{key: string, secret: string}|null
     */
    protected ?array $credentials = null;

    public function __construct(?string $region = null)
    {
        $this->region = $region;
    }

    public function name(): string
    {
        return 'ses';
    }

    /** SES offers every optional transport feature. */
    public function supports(string $capability): bool
    {
        return in_array($capability, [
            Capability::TENANTS,
            Capability::CONFIGURATION_SETS,
            Capability::TRACKING_DOMAINS,
            Capability::NOTIFICATION_TOPICS,
            Capability::RECEIVING,
            Capability::DELIVERY_EVENTS,
            Capability::MAIL_FROM,
            Capability::PROVIDER_SUPPRESSION,
        ], true);
    }

    /** The region every call on this instance goes to. */
    public function region(): string
    {
        return $this->region ?? SesRegions::default();
    }

    /**
     * This client pointed at $region. Every SES resource is regional
     * (identities, tenants, configuration sets, suppression lists), so a
     * domain's calls must go through its own region. Same region = the same
     * instance, which keeps a test fake's recorded calls in one place.
     */
    public function forRegion(?string $region): static
    {
        if ($region === null || $region === $this->region()) {
            return $this;
        }

        $clone = clone $this;
        $clone->region = $region;
        $clone->client = null;
        $clone->v1Client = null;

        return $clone;
    }

    /**
     * This client using a Superadmin > SES accounts row's keys. An account
     * that uses the env keys (the main one) returns this same instance.
     */
    public function forAccount(\App\Models\SesAccount $account): static
    {
        $credentials = $account->credentials();
        if ($credentials === null) {
            return $this;
        }

        $clone = clone $this;
        $clone->credentials = $credentials;
        $clone->client = null;
        $clone->v1Client = null;

        return $clone;
    }

    /** @return array{key: mixed, secret: mixed} */
    protected function credentialsForSdk(): array
    {
        return $this->credentials ?? [
            'key' => config('services.ses.key'),
            'secret' => config('services.ses.secret'),
        ];
    }

    protected function client(): SesV2Client
    {
        return $this->client ??= new SesV2Client([
            'version' => 'latest',
            'region' => $this->region(),
            'credentials' => $this->credentialsForSdk(),
        ]);
    }

    protected function v1(): \Aws\Ses\SesClient
    {
        return $this->v1Client ??= new \Aws\Ses\SesClient([
            'version' => 'latest',
            'region' => $this->region(),
            'credentials' => $this->credentialsForSdk(),
        ]);
    }

    /**
     * Point the identity's Bounce/Complaint/Delivery notifications at our SNS
     * topic. Without this a domain sends completely blind: bounces and
     * complaints never reach the webhook (no auto-suppression, no kill-switch
     * stats) and the dashboard never shows Delivered.
     *
     * Returns false when skipped (no topic ARN configured, e.g. local dev) so
     * callers don't record the identity as configured.
     */
    public function setNotificationTopics(string $domain): bool
    {
        $topicArn = SesRegions::topicArn($this->region());

        if (! $topicArn) {
            Log::warning('SNS_TOPIC_ARN not configured; skipping notification topics', ['domain' => $domain]);

            return false;
        }

        foreach (['Bounce', 'Complaint', 'Delivery'] as $type) {
            $this->v1()->setIdentityNotificationTopic([
                'Identity' => $domain,
                'NotificationType' => $type,
                'SnsTopic' => $topicArn,
            ]);
        }

        return true;
    }

    /**
     * Create a domain identity. SES generates the DKIM key pair and returns the
     * three CNAME tokens the customer must add to their DNS.
     *
     * @return array{tokens: array<int, string>, status: string}
     */
    public function createDomainIdentity(string $domain): array
    {
        try {
            $result = $this->client()->createEmailIdentity([
                'EmailIdentity' => $domain,
            ]);

            return [
                'tokens' => $result['DkimAttributes']['Tokens'] ?? [],
                'status' => $result['DkimAttributes']['Status'] ?? 'PENDING',
            ];
        } catch (AwsException $e) {
            // SES identities are account-wide, so the identity may already exist
            // (added earlier, restored after a delete, or created by another
            // tenant). Reuse its existing DKIM tokens instead of 500ing - actual
            // ownership is still gated when the domain is verified (see
            // DomainController::verify).
            if ($e->getAwsErrorCode() === 'AlreadyExistsException') {
                $existing = $this->getIdentity($domain);

                return [
                    'tokens' => $existing['tokens'],
                    'status' => $existing['dkim_status'],
                ];
            }

            throw $e;
        }
    }

    /**
     * Delete a domain identity from SES so it stops counting against the shared
     * account. Tolerates an already-absent identity so our own deletion still
     * proceeds.
     */
    public function deleteEmailIdentity(string $domain): void
    {
        try {
            $this->client()->deleteEmailIdentity([
                'EmailIdentity' => $domain,
            ]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
        }
    }

    /**
     * Configure a custom MAIL FROM domain on the identity so mailbox providers
     * show the customer's domain as "mailed-by" (Return-Path) instead of
     * amazonses.com. USE_DEFAULT_VALUE means SES falls back to its own
     * Return-Path while the customer's MX record is missing, so sending is
     * never blocked by this.
     */
    public function setMailFromDomain(string $domain, string $mailFromDomain): void
    {
        $this->client()->putEmailIdentityMailFromAttributes([
            'EmailIdentity' => $domain,
            'MailFromDomain' => $mailFromDomain,
            'BehaviorOnMxFailure' => 'USE_DEFAULT_VALUE',
        ]);
    }

    /**
     * Fetch the current verification + DKIM + MAIL FROM status for a domain
     * identity. MailFromAttributes is absent until a custom MAIL FROM has been
     * configured, hence the nullable fields.
     *
     * @return array{verified: bool, dkim_status: string, tokens: array<int, string>, mail_from_domain: ?string, mail_from_status: ?string}
     */
    public function getIdentity(string $domain): array
    {
        $result = $this->client()->getEmailIdentity([
            'EmailIdentity' => $domain,
        ]);

        return [
            'verified' => (bool) ($result['VerifiedForSendingStatus'] ?? false),
            'dkim_status' => $result['DkimAttributes']['Status'] ?? 'PENDING',
            'tokens' => $result['DkimAttributes']['Tokens'] ?? [],
            'mail_from_domain' => $result['MailFromAttributes']['MailFromDomain'] ?? null,
            'mail_from_status' => $result['MailFromAttributes']['MailFromDomainStatus'] ?? null,
        ];
    }

    /**
     * Create the customer's SES tenant if it doesn't exist yet. Tenants give
     * per-customer reputation isolation: AWS tracks bounce/complaint rates per
     * tenant and pauses just that tenant (SendingStatus DISABLED) instead of
     * the whole shared account.
     *
     * Returns false when skipped (no AWS account id configured, local dev).
     */
    public function ensureTenant(string $tenantName): bool
    {
        if (! config('services.ses.account_id')) {
            Log::warning('AWS_ACCOUNT_ID not configured; skipping tenant setup', ['tenant' => $tenantName]);

            return false;
        }

        try {
            $this->client()->createTenant(['TenantName' => $tenantName]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'AlreadyExistsException') {
                throw $e;
            }
        }

        return true;
    }

    /**
     * Associate a domain identity with a tenant so sends carrying TenantName
     * may use it and its reputation accrues to that tenant.
     *
     * Returns false when skipped (no AWS account id configured).
     */
    public function associateIdentityWithTenant(string $tenantName, string $domain): bool
    {
        $accountId = config('services.ses.account_id');

        if (! $accountId) {
            Log::warning('AWS_ACCOUNT_ID not configured; skipping tenant association', ['domain' => $domain]);

            return false;
        }

        $region = $this->region();

        try {
            $this->client()->createTenantResourceAssociation([
                'TenantName' => $tenantName,
                'ResourceArn' => "arn:aws:ses:{$region}:{$accountId}:identity/{$domain}",
            ]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'AlreadyExistsException') {
                throw $e;
            }
        }

        return true;
    }

    /**
     * Remove a domain identity from a tenant (domain deletion). Tolerates an
     * association that never existed.
     */
    public function dissociateIdentityFromTenant(string $tenantName, string $domain): void
    {
        $accountId = config('services.ses.account_id');

        if (! $accountId) {
            return;
        }

        $region = $this->region();

        try {
            $this->client()->deleteTenantResourceAssociation([
                'TenantName' => $tenantName,
                'ResourceArn' => "arn:aws:ses:{$region}:{$accountId}:identity/{$domain}",
            ]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
        }
    }

    /**
     * The tenant record: AWS's live sending verdict (ENABLED, REINSTATED, or
     * DISABLED = paused for reputation) plus its suppression attributes.
     * Null when unknown/unavailable - callers treat that as "no signal",
     * never as healthy.
     *
     * @return array{sending_status: ?string, suppression_scope: ?string, suppressed_reasons: array<int, string>}|null
     */
    public function getTenant(string $tenantName): ?array
    {
        try {
            $tenant = $this->client()->getTenant(['TenantName' => $tenantName])['Tenant'] ?? [];

            return [
                'sending_status' => $tenant['SendingStatus'] ?? null,
                'suppression_scope' => $tenant['SuppressionAttributes']['SuppressionScope'] ?? null,
                'suppressed_reasons' => array_values($tenant['SuppressionAttributes']['SuppressedReasons'] ?? []),
            ];
        } catch (\Throwable $e) {
            Log::warning('SES get tenant failed', ['tenant' => $tenantName, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function getTenantSendingStatus(string $tenantName): ?string
    {
        return $this->getTenant($tenantName)['sending_status'] ?? null;
    }

    /**
     * The whole SES account picture in this client's region (GetAccount):
     * enforcement status, production access, whether sending is on, and the
     * quota. Throws on any AWS error - the caller decides what that means.
     * IAM: ses:GetAccount.
     *
     * @return array{enforcement: ?string, production: bool, sending_enabled: bool, max_send_rate: ?float, max_24h_send: ?float, sent_24h: ?float}
     */
    public function accountSnapshot(): array
    {
        $r = $this->client()->getAccount();

        return [
            'enforcement' => $r['EnforcementStatus'] ?? null,
            'production' => (bool) ($r['ProductionAccessEnabled'] ?? false),
            'sending_enabled' => (bool) ($r['SendingEnabled'] ?? false),
            'max_send_rate' => isset($r['SendQuota']['MaxSendRate']) ? (float) $r['SendQuota']['MaxSendRate'] : null,
            'max_24h_send' => isset($r['SendQuota']['Max24HourSend']) ? (float) $r['SendQuota']['Max24HourSend'] : null,
            'sent_24h' => isset($r['SendQuota']['SentLast24Hours']) ? (float) $r['SendQuota']['SentLast24Hours'] : null,
        ];
    }

    /**
     * The SES account's status in this client's region: HEALTHY, PROBATION
     * (under review, can still send) or SHUTDOWN (sending paused). Null when
     * unavailable - "no signal", never healthy. IAM: ses:GetAccount.
     */
    public function accountEnforcementStatus(): ?string
    {
        try {
            return $this->client()->getAccount()['EnforcementStatus'] ?? null;
        } catch (\Throwable $e) {
            Log::warning('SES get account failed', ['region' => $this->region(), 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Give the tenant its own suppression list (scope TENANT) - so another
     * customer's bounces never block this one's recipients - or return it to
     * the shared account list (ACCOUNT). SES insists on scope and reasons
     * together. IAM: ses:PutTenantSuppressionAttributes. Returns false when
     * skipped (no account id); throws when SES refuses.
     *
     * @param  array<int, string>  $reasons
     */
    public function putTenantSuppressionAttributes(string $tenantName, string $scope = 'TENANT', array $reasons = ['BOUNCE', 'COMPLAINT']): bool
    {
        if (! config('services.ses.account_id')) {
            Log::warning('AWS_ACCOUNT_ID not configured; skipping tenant suppression scope', ['tenant' => $tenantName]);

            return false;
        }

        $this->client()->putTenantSuppressionAttributes([
            'TenantName' => $tenantName,
            'SuppressionScope' => $scope,
            'SuppressedReasons' => array_values($reasons),
        ]);

        return true;
    }

    /** Name of the SNS event destination ses:setup-config-set manages. */
    public const EVENT_DESTINATION = 'sns-events';

    /**
     * Events the configuration set publishes. SEND is deliberately absent
     * (logSend() already records "accepted"); RENDERING_FAILURE and
     * SUBSCRIPTION only occur with SES templates / list management, which
     * this platform does not use.
     */
    public const EVENT_TYPES = ['REJECT', 'BOUNCE', 'COMPLAINT', 'DELIVERY', 'DELIVERY_DELAY', 'OPEN', 'CLICK'];

    /**
     * ARN of a configuration set in this account, or null when the account id
     * (or the name) is unset - the same "tenant features quietly skip" rule
     * as the identity ARNs above.
     */
    public function configurationSetArn(?string $name = null): ?string
    {
        $name ??= config('services.ses.configuration_set');
        $accountId = config('services.ses.account_id');

        if (! $name || ! $accountId) {
            return null;
        }

        return 'arn:aws:ses:'.$this->region().":{$accountId}:configuration-set/{$name}";
    }

    /** Create the configuration set if it does not exist. Returns created|unchanged. */
    public function ensureConfigurationSet(string $name): string
    {
        try {
            $this->client()->getConfigurationSet(['ConfigurationSetName' => $name]);

            return 'unchanged';
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
        }

        $this->client()->createConfigurationSet(['ConfigurationSetName' => $name]);

        return 'created';
    }

    /**
     * Make $redirectDomain (the customer's tracking subdomain, CNAMEd to
     * r.<region>.awstrack.me) the host tracked links and the open pixel use
     * for this set. HttpsPolicy OPTIONAL: SES only serves a custom redirect
     * domain over HTTPS behind a proxy of our own, which does not exist.
     */
    public function putTrackingDomain(string $name, string $redirectDomain): void
    {
        $this->client()->putConfigurationSetTrackingOptions([
            'ConfigurationSetName' => $name,
            'CustomRedirectDomain' => $redirectDomain,
            'HttpsPolicy' => 'OPTIONAL',
        ]);
    }

    /** Undo associateConfigSetWithTenant(); tolerates an association that never existed. */
    public function dissociateConfigSetFromTenant(string $tenantName, string $name): void
    {
        $arn = $this->configurationSetArn($name);

        if (! $arn) {
            return;
        }

        try {
            $this->client()->deleteTenantResourceAssociation([
                'TenantName' => $tenantName,
                'ResourceArn' => $arn,
            ]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
        }
    }

    /** Delete a configuration set; an already-absent one is fine. */
    public function deleteConfigurationSet(string $name): void
    {
        try {
            $this->client()->deleteConfigurationSet(['ConfigurationSetName' => $name]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
        }
    }

    /**
     * Point the set's SNS event destination at our topic with exactly $types.
     * Returns created|updated|unchanged. The topic's access policy must allow
     * ses.amazonaws.com to publish for this set's ARN - SES checks that when
     * the destination is created (deploy step 0 in CLAUDE.md).
     *
     * @param  array<int, string>  $types
     */
    public function ensureEventDestination(string $name, string $topicArn, array $types = self::EVENT_TYPES): string
    {
        $existing = null;
        $result = $this->client()->getConfigurationSetEventDestinations(['ConfigurationSetName' => $name]);
        foreach ($result['EventDestinations'] ?? [] as $destination) {
            if (($destination['Name'] ?? null) === self::EVENT_DESTINATION) {
                $existing = $destination;
                break;
            }
        }

        $definition = [
            'Enabled' => true,
            'MatchingEventTypes' => array_values($types),
            'SnsDestination' => ['TopicArn' => $topicArn],
        ];

        if ($existing === null) {
            $this->client()->createConfigurationSetEventDestination([
                'ConfigurationSetName' => $name,
                'EventDestinationName' => self::EVENT_DESTINATION,
                'EventDestination' => $definition,
            ]);

            return 'created';
        }

        $current = $existing['MatchingEventTypes'] ?? [];
        sort($current);
        $wanted = array_values($types);
        sort($wanted);
        if ($current === $wanted && ($existing['Enabled'] ?? false) && ($existing['SnsDestination']['TopicArn'] ?? null) === $topicArn) {
            return 'unchanged';
        }

        $this->client()->updateConfigurationSetEventDestination([
            'ConfigurationSetName' => $name,
            'EventDestinationName' => self::EVENT_DESTINATION,
            'EventDestination' => $definition,
        ]);

        return 'updated';
    }

    /**
     * Associate the configuration set with a tenant. SES: "the email sending
     * operation will only succeed if all referenced resources (identities,
     * configuration sets, and templates) are associated with this tenant" -
     * so a send may only carry TenantName AND ConfigurationSetName once this
     * has happened (users.ses_config_set). Returns false when skipped.
     */
    public function associateConfigSetWithTenant(string $tenantName, ?string $name = null): bool
    {
        $arn = $this->configurationSetArn($name);

        if (! $arn) {
            return false;
        }

        try {
            $this->client()->createTenantResourceAssociation([
                'TenantName' => $tenantName,
                'ResourceArn' => $arn,
            ]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'AlreadyExistsException') {
                throw $e;
            }
        }

        return true;
    }

    /**
     * Every resource associated with a tenant (identities, configuration
     * sets, templates) - read-only, for ses:tenants:audit.
     *
     * @return array<int, array{type: string, arn: string}>
     */
    public function listTenantResources(string $tenantName): array
    {
        $resources = [];
        $token = null;

        do {
            $args = ['TenantName' => $tenantName, 'PageSize' => 100];
            if ($token) {
                $args['NextToken'] = $token;
            }
            $result = $this->client()->listTenantResources($args);
            foreach ($result['TenantResources'] ?? [] as $resource) {
                $resources[] = ['type' => (string) ($resource['ResourceType'] ?? ''), 'arn' => (string) ($resource['ResourceArn'] ?? '')];
            }
            $token = $result['NextToken'] ?? null;
        } while ($token);

        return $resources;
    }

    /** @return array<int, string> Tenant names in this account/region. */
    public function listTenants(): array
    {
        $names = [];
        $token = null;

        do {
            $args = ['PageSize' => 100];
            if ($token) {
                $args['NextToken'] = $token;
            }
            $result = $this->client()->listTenants($args);
            foreach ($result['Tenants'] ?? [] as $tenant) {
                $names[] = (string) ($tenant['TenantName'] ?? '');
            }
            $token = $result['NextToken'] ?? null;
        } while ($token);

        return array_values(array_filter($names));
    }

    /**
     * Send a pre-built raw MIME message (used by the SMTP relay path and by
     * the HTTP API after we assemble MIME).
     *
     * $recipients is the ENVELOPE - the list SendCore ran the suppression and
     * recipient-cap rails over. It must be passed as Destination: without it
     * SES derives recipients from the message's own To:/Cc:/Bcc: headers, so a
     * raw body could carry hundreds of addresses (suppressed ones included)
     * past rails that only ever saw the envelope.
     *
     * $options takes the same configuration_set / tracking keys as sendEmail().
     * NOTE: a test fake overriding this must carry the same signature
     * (tests/Feature/SendCoreTest).
     *
     * @param  array<int, string>  $recipients
     * @param  array<string, mixed>  $options
     */
    public function sendRaw(string $rawMessage, array $recipients, ?string $tenantName = null, array $options = []): string
    {
        $result = $this->client()->sendEmail($this->rawEmailArgs($rawMessage, $recipients, $tenantName, $options));

        return $result['MessageId'];
    }

    /**
     * Pure builder for the raw SendEmail request (see sendRaw). Public and
     * client-free for the same reason as simpleEmailArgs().
     *
     * @param  array<int, string>  $recipients
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function rawEmailArgs(string $rawMessage, array $recipients, ?string $tenantName, array $options = []): array
    {
        $args = [
            'Content' => [
                'Raw' => ['Data' => $rawMessage],
            ],
            'Destination' => ['ToAddresses' => array_values($recipients)],
        ];

        if ($tenantName) {
            $args['TenantName'] = $tenantName;
        }

        $this->applyConfigurationSet($args, $options);

        return $args;
    }

    /**
     * ConfigurationSetName + the per-message tracking override, only when
     * SendCore decided a set may go on this send (see SendCore::sesOptions -
     * a tenant send with an unassociated set is refused by SES). The override
     * is always explicit, both flags, so no message relies on the set's
     * defaults; FeatureStatus is a string enum, not a boolean.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $options
     */
    protected function applyConfigurationSet(array &$args, array $options): void
    {
        $set = $options['configuration_set'] ?? null;
        if (! is_string($set) || $set === '') {
            return;
        }

        $args['ConfigurationSetName'] = $set;

        if (is_array($options['tracking'] ?? null)) {
            $args['ConfigurationOverrides'] = ['Tracking' => [
                'OpenTrackingEnabled' => ! empty($options['tracking']['opens']) ? 'ENABLED' : 'DISABLED',
                'ClickTrackingEnabled' => ! empty($options['tracking']['clicks']) ? 'ENABLED' : 'DISABLED',
            ]];
        }
    }

    /** SES caps a message at this many headers (MessageHeaderList.max). */
    public const MAX_HEADERS = 15;

    /**
     * Send a simple email built from parts.
     *
     * $headers (Name => Value) are SYSTEM headers - broadcasts use them for
     * List-Unsubscribe / List-Unsubscribe-Post. $options carries everything
     * the public API added on top (cc/bcc, a reply-to list, customer headers,
     * attachments, tags) plus configuration_set / tracking from
     * SendCore::sesOptions(); a customer header never overrides a system header.
     *
     * NOTE: adding params here fatals any test fake overriding this method
     * with a narrower signature - update the anonymous SesClient subclasses in
     * tests/Feature/{BroadcastSendTest, SendCoreTest, SesTenantTest,
     * SmtpRelayFromNameTest, SuperadminApiTest, VoucherEffectiveLimitsTest}.
     *
     * @param  array<int, string>  $to
     * @param  array<string, string>|null  $headers
     * @param  array{
     *     cc?: list<string>,
     *     bcc?: list<string>,
     *     reply_to?: list<string>,
     *     headers?: array<string, string>,
     *     attachments?: list<array{content: string, filename: string, content_type?: ?string, content_id?: ?string, disposition?: ?string}>,
     *     tags?: list<array{name: string, value: string}>,
     *     configuration_set?: string,
     *     tracking?: array{opens: bool, clicks: bool}
     * }  $options  attachments[].content is RAW bytes (the SDK base64-encodes blobs on the wire).
     */
    public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
    {
        $result = $this->client()->sendEmail(
            $this->simpleEmailArgs($from, $to, $subject, $html, $text, $replyTo, $tenantName, $headers, $options)
        );

        return $result['MessageId'];
    }

    /**
     * Pure builder for the SendEmail request. Public and client-free so the
     * SES contract (header cap, attachment field mapping, tag shape) is
     * testable on a fake without touching AWS.
     *
     * @param  array<int, string>  $to
     * @param  array<string, string>|null  $headers
     * @param  array<string, mixed>  $options  See sendEmail().
     * @return array<string, mixed>
     */
    public function simpleEmailArgs(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo, ?string $tenantName, ?array $headers, array $options): array
    {
        $body = [];
        if ($html !== null) {
            $body['Html'] = ['Data' => $html, 'Charset' => 'UTF-8'];
        }
        if ($text !== null) {
            $body['Text'] = ['Data' => $text, 'Charset' => 'UTF-8'];
        }

        // Three separate lists - SES addresses each the way a mail client
        // would. The rails already ran over the merged set in SendCore.
        $destination = ['ToAddresses' => array_values($to)];
        if (! empty($options['cc'])) {
            $destination['CcAddresses'] = array_values($options['cc']);
        }
        if (! empty($options['bcc'])) {
            $destination['BccAddresses'] = array_values($options['bcc']);
        }

        $args = [
            'FromEmailAddress' => $from,
            'Destination' => $destination,
            'Content' => [
                'Simple' => [
                    'Subject' => ['Data' => $subject, 'Charset' => 'UTF-8'],
                    'Body' => $body,
                ],
            ],
        ];

        // System headers first, then customer headers that do not clash by
        // name. SES allows 15 in total; if that ever overflows it is the
        // customer's headers that drop, never List-Unsubscribe.
        $merged = [];
        foreach ((array) $headers as $name => $value) {
            $merged[strtolower((string) $name)] = ['Name' => (string) $name, 'Value' => (string) $value];
        }
        foreach ($options['headers'] ?? [] as $name => $value) {
            $key = strtolower((string) $name);
            if (! isset($merged[$key])) {
                $merged[$key] = ['Name' => (string) $name, 'Value' => (string) $value];
            }
        }
        if ($merged) {
            if (count($merged) > self::MAX_HEADERS) {
                Log::warning('SES headers truncated', ['dropped' => count($merged) - self::MAX_HEADERS]);
                $merged = array_slice($merged, 0, self::MAX_HEADERS);
            }
            $args['Content']['Simple']['Headers'] = array_values($merged);
        }

        if (! empty($options['attachments'])) {
            $args['Content']['Simple']['Attachments'] = array_map(fn (array $a) => array_filter([
                'RawContent' => $a['content'],
                'FileName' => $a['filename'],
                'ContentType' => $a['content_type'] ?? null,
                'ContentId' => $a['content_id'] ?? null,
                'ContentDisposition' => strtoupper($a['disposition'] ?? (isset($a['content_id']) ? 'inline' : 'attachment')),
                'ContentTransferEncoding' => 'BASE64',
            ], fn ($v) => $v !== null), array_values($options['attachments']));
        }

        $replyTos = array_values(array_unique(array_filter(array_merge(
            $replyTo ? [$replyTo] : [],
            $options['reply_to'] ?? [],
        ))));
        if ($replyTos) {
            $args['ReplyToAddresses'] = $replyTos;
        }

        if (! empty($options['tags'])) {
            $args['EmailTags'] = array_map(
                fn (array $t) => ['Name' => (string) $t['name'], 'Value' => (string) $t['value']],
                array_values($options['tags']),
            );
        }

        if ($tenantName) {
            $args['TenantName'] = $tenantName;
        }

        $this->applyConfigurationSet($args, $options);

        return $args;
    }

    /**
     * Add an address to a SES suppression list so AWS itself stops attempting
     * delivery - defence in depth alongside our own table. With $tenantName
     * the entry lands on that tenant's own list (per-customer isolation);
     * without it, on the shared account-level list (unattributed bounces,
     * users whose tenant is still account-scoped). Manual rows never reach
     * SES: its reasons are BOUNCE|COMPLAINT only, and our rail refuses them
     * anyway. True when SES accepted it; a failure is a warning, never an
     * exception - suppression must not break the event that caused it.
     */
    public function suppress(string $address, string $reason, ?string $tenantName = null): bool
    {
        if ($reason === 'manual') {
            return false;
        }

        try {
            $args = [
                'EmailAddress' => $address,
                'Reason' => $reason === 'complaint' ? 'COMPLAINT' : 'BOUNCE',
            ];
            if ($tenantName) {
                $args['TenantName'] = $tenantName;
            }
            $this->client()->putSuppressedDestination($args);

            return true;
        } catch (\Throwable $e) {
            Log::warning('SES suppress failed', ['address' => $address, 'tenant' => $tenantName, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The mirror of suppress(): drop the address from the SES account-level
     * suppression list. Without it a dashboard "remove" only clears our row
     * and SES keeps refusing the address (as an OnAccountSuppressionList
     * bounce, which would re-suppress it). IAM: ses:DeleteSuppressedDestination.
     *
     * The suppression-list API is throttled hard (about one request a second,
     * account-wide): a burst - the release command, a customer clearing a
     * list - gets TooManyRequestsException. Back off and retry before giving
     * up; the caller decides what a false means. $tenantName targets that
     * tenant's list; removing from a tenant list never touches the account
     * list (SES keeps them independent), and vice versa.
     */
    public function unsuppress(string $address, ?string $tenantName = null): bool
    {
        $args = ['EmailAddress' => $address];
        if ($tenantName) {
            $args['TenantName'] = $tenantName;
        }

        $delay = 1;
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            try {
                $this->client()->deleteSuppressedDestination($args);

                return true;
            } catch (\Throwable $e) {
                $code = $e instanceof AwsException ? $e->getAwsErrorCode() : null;
                // Not on the list is the common case (SES only auto-adds hard
                // bounces) and not worth a warning.
                if ($code === 'NotFoundException') {
                    return true;
                }
                if ($code === 'TooManyRequestsException' && $attempt < 4) {
                    sleep($delay);
                    $delay *= 2;

                    continue;
                }
                Log::warning('SES unsuppress failed', ['address' => $address, 'tenant' => $tenantName, 'error' => $e->getMessage()]);

                return false;
            }
        }

        return false;
    }

    /**
     * Inbound: make sure the receipt rule set exists, holds one catch-all
     * rule that stores the raw message in $bucket and notifies $topicArn, and
     * is the region's ACTIVE set. Receipt rules are an SES v1 API, and only
     * one rule set can be active per region per account. Idempotent - every
     * step tolerates "already there". Returns what it did, for the command.
     *
     * The rule has no recipient filter on purpose: it covers every identity
     * verified in this region, and ProcessInboundEmail decides which customer
     * domain (if any) a message belongs to. A rule per domain would hit SES's
     * 200-rules-per-set limit and would need an AWS call per toggle.
     *
     * IAM: ses:CreateReceiptRuleSet, ses:DescribeReceiptRuleSet,
     * ses:CreateReceiptRule, ses:UpdateReceiptRule, ses:SetActiveReceiptRuleSet,
     * ses:DescribeActiveReceiptRuleSet.
     *
     * @return list<string>
     */
    public function ensureReceiptRules(string $ruleSet, string $bucket, string $prefix, string $topicArn, bool $dryRun = false): array
    {
        $done = [];
        $rule = [
            'Name' => 'sendscape-catch-all',
            'Enabled' => true,
            'TlsPolicy' => 'Optional',
            'ScanEnabled' => true,
            'Recipients' => [],
            'Actions' => [[
                'S3Action' => [
                    'BucketName' => $bucket,
                    'ObjectKeyPrefix' => $prefix,
                    'TopicArn' => $topicArn,
                ],
            ]],
        ];

        $existing = null;
        try {
            $existing = $this->v1()->describeReceiptRuleSet(['RuleSetName' => $ruleSet]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'RuleSetDoesNotExist') {
                throw $e;
            }
        }

        if ($existing === null) {
            $done[] = "create rule set {$ruleSet}";
            $dryRun || $this->v1()->createReceiptRuleSet(['RuleSetName' => $ruleSet]);
        }

        $hasRule = collect($existing['Rules'] ?? [])->contains(fn ($r) => ($r['Name'] ?? null) === $rule['Name']);
        $done[] = ($hasRule ? 'update' : 'create')." rule {$rule['Name']} -> s3://{$bucket}/{$prefix} + {$topicArn}";
        if (! $dryRun) {
            $hasRule
                ? $this->v1()->updateReceiptRule(['RuleSetName' => $ruleSet, 'Rule' => $rule])
                : $this->v1()->createReceiptRule(['RuleSetName' => $ruleSet, 'Rule' => $rule]);
        }

        $active = $this->v1()->describeActiveReceiptRuleSet()['Metadata']['Name'] ?? null;
        if ($active !== $ruleSet) {
            $done[] = "activate rule set {$ruleSet}".($active ? " (replacing {$active})" : '');
            $dryRun || $this->v1()->setActiveReceiptRuleSet(['RuleSetName' => $ruleSet]);
        }

        return $done;
    }
}
