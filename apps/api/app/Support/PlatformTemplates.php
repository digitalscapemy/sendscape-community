<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Every email Sendscape itself sends, as editable templates.
 *
 * One entry per VARIANT, not per Mailable: QuotaAlert's three states, a
 * domain verified vs failed, and so on each get their own key, so an operator
 * edits a plain template instead of a template full of branches.
 *
 * The default subject and preheader live here; the default body is the file
 * resources/mail-templates/{key}.html. A row in platform_email_templates
 * overrides any of the three (PlatformTemplateStore), and deleting the row is
 * "reset to default". Bodies are HTML with:
 *
 *   {{var}} / {{var|fallback}}        - values from the Mailable (escaped)
 *   {{#if var}}...{{else}}...{{/if}}   - optional blocks (empty / "0" = false)
 *   [button url="..."]Label[/button], [callout tone="warning"]..[/callout],
 *   [stats][row label="..."]value[/row][/stats], [code]..[/code],
 *   [eyebrow]..[/eyebrow], [muted]..[/muted], [divider]
 *
 * which PlatformTemplateRenderer expands into email-safe, branded markup.
 *
 * can_disable: false for anything the account cannot work without (codes,
 * resets, security, receipts, invitations) - the operator can reword those
 * but never switch them off.
 */
class PlatformTemplates
{
    public const CATEGORIES = [
        'account' => 'Account',
        'security' => 'Security',
        'sending' => 'Sending',
        'team' => 'Team',
        'news' => 'Product news',
        'internal' => 'Internal',
    ];

    /** Available in every template. */
    public const GLOBAL_VARS = [
        'app_name' => ['Product name', 'Sendscape'],
        'dashboard_url' => ['Dashboard home', 'https://sendscape.ai/user'],
        'support_email' => ['Support address', 'support@sendscape.ai'],
        'year' => ['Current year', '2026'],
    ];

    /**
     * Templates an edition package added (see extend()), and the directory
     * each one's default body lives in.
     *
     * @var array<string, array>
     */
    protected static array $extra = [];

    /** @var array<string, string> key => directory of {key}.html */
    protected static array $extraDirs = [];

    /** @var array<string, string> */
    protected static array $extraCategories = [];

    /**
     * Add an edition package's own emails (Cloud: billing, affiliate...).
     * Bodies are {key}.html files in $htmlDir.
     *
     * @param  array<string, array>  $templates  Same shape as all().
     * @param  array<string, string>  $categories  category key => label
     */
    public static function extend(array $templates, string $htmlDir, array $categories = []): void
    {
        foreach ($templates as $key => $def) {
            self::$extra[$key] = $def;
            self::$extraDirs[$key] = rtrim($htmlDir, '/'.DIRECTORY_SEPARATOR);
        }
        self::$extraCategories = $categories + self::$extraCategories;
    }

    /**
     * Replace the shipped default body of core templates (same key, same
     * vars) with {key}.html files from $htmlDir. Cloud uses it for the quota
     * emails, which point at plans and extra emails there.
     *
     * @param  list<string>  $keys
     */
    public static function overrideBodies(array $keys, string $htmlDir): void
    {
        foreach ($keys as $key) {
            self::$extraDirs[$key] = rtrim($htmlDir, '/'.DIRECTORY_SEPARATOR);
        }
    }

    /** @return array<string, string> category key => label */
    public static function categories(): array
    {
        return self::CATEGORIES + self::$extraCategories;
    }

    /** @return array<string, array> */
    public static function all(): array
    {
        return self::core() + self::$extra;
    }

    /** @return array<string, array> */
    protected static function core(): array
    {
        $user = ['user_name' => ['Recipient name', 'Alex Tan']];
        $security = $user + [
            'label' => ['Name of the key, credential or app (may be empty)', 'Production server'],
            'ip' => ['IP address (may be empty)', '203.0.113.24'],
            'device' => ['Device / browser (may be empty)', 'Chrome on macOS'],
            'happened_at' => ['When it happened', '29/10/2026 14:05 (UTC+8)'],
            'profile_url' => ['Profile & security page', 'https://sendscape.ai/user/profile'],
        ];

        return [
            // ---- Account ------------------------------------------------
            'account.verify_email' => [
                'category' => 'account', 'label' => 'Verification code',
                'description' => 'The one-time code that confirms a new account owns its email address.',
                'subject' => '{{code}} is your Sendscape verification code',
                'preheader' => 'Your code expires in {{minutes}} minutes.',
                'can_disable' => false,
                'vars' => $user + [
                    'user_email' => ['Address being verified', 'alex@example.com'],
                    'code' => ['The 6-digit code', '482913'],
                    'minutes' => ['Minutes until it expires', '15'],
                ],
            ],
            'account.welcome' => [
                'category' => 'account', 'label' => 'Welcome',
                'description' => 'Sent once, right after the email address is verified.',
                'subject' => 'Welcome to Sendscape',
                'preheader' => 'Verify a domain, then send your first email.',
                'can_disable' => true,
                'vars' => $user + [
                    'monthly_limit' => ['Free plan emails per month', '5,000'],
                    'daily_limit' => ['Free plan emails per day', '200'],
                    'domains_url' => ['Domains page', 'https://sendscape.ai/user/domains'],
                    'docs_url' => ['Docs', 'https://sendscape.ai/docs'],
                ],
            ],
            'account.paused' => [
                'category' => 'account', 'label' => 'Sending paused',
                'description' => 'Sending was paused, automatically or by an operator. Carries the reason, the numbers and the appeal button.',
                'subject' => 'Sending paused on your Sendscape account',
                'preheader' => 'Here is why, what to fix, and how to appeal.',
                'can_disable' => false,
                'vars' => $user + [
                    'reason' => ['Why it was paused', 'Complaint rate 0.14% in the last 24 hours exceeded limit.'],
                    'explanation' => ['Plain-language explanation', 'Recipients reported your email as spam more often than allowed in the last 24 hours.'],
                    'metric_label' => ['Triggering metric (may be empty)', 'Complaint rate (last 24h)'],
                    'metric_value' => ['Its value (may be empty)', '0.14%'],
                    'metric_limit' => ['The limit (may be empty)', '0.1%'],
                    'fix_1' => ['Fix step 1 (may be empty)', 'Stop sending to anyone who did not explicitly ask to hear from you.'],
                    'fix_2' => ['Fix step 2 (may be empty)', 'Remove purchased, rented, scraped or old lists entirely.'],
                    'fix_3' => ['Fix step 3 (may be empty)', 'Make the unsubscribe link easy to find.'],
                    'fix_4' => ['Fix step 4 (may be empty)', ''],
                    'fix_5' => ['Fix step 5 (may be empty)', ''],
                    'appeal_url' => ['Appeal form', 'https://sendscape.ai/user/appeals/new?restriction=12'],
                    'health_url' => ['Account health page', 'https://sendscape.ai/user/health'],
                    'docs_url' => ['The rule that applies', 'https://sendscape.ai/policies/sending-health#complaint-rate'],
                    'policy_url' => ['Enforcement & Appeals policy', 'https://sendscape.ai/policies/enforcement'],
                    'restricted_at' => ['When it happened', '13 Nov 2026, 14:05 (UTC)'],
                    'overview_url' => ['Dashboard overview', 'https://sendscape.ai/user'],
                    'suppressions_url' => ['Suppressions page', 'https://sendscape.ai/user/suppressions'],
                    'bounces_url' => ['Bounced addresses', 'https://sendscape.ai/user/suppressions?tab=bounced'],
                    'strike_number' => ['Which reputation pause this is in the last 30 days (may be empty)', '2'],
                    'strike_max' => ['Pauses allowed before a suspension (may be empty)', '3'],
                    'final_warning' => ['"1" on the last pause before a suspension (may be empty)', ''],
                    'auto_resume_at' => ['When sending resumes by itself (may be empty)', '14 Nov 2026, 14:05 (Asia/Kuala_Lumpur)'],
                    'top_domain' => ['Final warning only: the sending domain with the most complaints/bounces in the 24h before the pause (may be empty)', 'news.example.com'],
                    'top_broadcast' => ['Final warning only: the broadcast with the most complaints/bounces, by subject (may be empty)', 'November newsletter'],
                ],
            ],
            'account.operator_message' => [
                'category' => 'account', 'label' => 'Message from an operator',
                'description' => 'A personal message an operator writes in superadmin > Users (a warning before a pause, a request for information). Subject and body are the operator\'s own text.',
                'subject' => '{{subject}}',
                'preheader' => 'A message from the Sendscape Trust & Safety team.',
                'can_disable' => false,
                'vars' => $user + [
                    'subject' => ['Subject the operator wrote', 'Your complaint rate needs attention'],
                    // Escaped and paragraphed in OperatorMessage::toHtml - raw only so the <p>/<br> survive.
                    'message_html' => ['Message the operator wrote (HTML paragraphs)', '<p>We noticed several spam complaints on your recent sends. Please check how these contacts signed up before your next campaign.</p>', true],
                    'is_warning' => ['"1" when sent as a warning', '1'],
                    'health_url' => ['Account health page', 'https://sendscape.ai/user/health'],
                    'overview_url' => ['Dashboard overview', 'https://sendscape.ai/user'],
                ],
            ],
            'account.review' => [
                'category' => 'account', 'label' => 'Account under review',
                'description' => 'A bounce or complaint rate went over the published limit. Sending continues while Trust & Safety reviews the account. Carries the numbers and what to fix.',
                'subject' => 'Your Sendscape account is under review',
                'preheader' => 'Sending continues - here is what to fix now.',
                'can_disable' => false,
                'vars' => $user + [
                    'reason' => ['What crossed the limit', 'Complaint rate 1.16% in the last 24 hours is over the limit.'],
                    'explanation' => ['Plain-language explanation', 'Recipients reported your email as spam more often than allowed in the last 24 hours.'],
                    'metric_label' => ['Triggering metric (may be empty)', 'Complaint rate (last 24h)'],
                    'metric_value' => ['Its value (may be empty)', '1.16%'],
                    'metric_limit' => ['The limit (may be empty)', '0.08%'],
                    'fix_1' => ['Fix step 1 (may be empty)', 'Stop sending to anyone who did not explicitly ask to hear from you.'],
                    'fix_2' => ['Fix step 2 (may be empty)', 'Remove purchased, rented, scraped or old lists entirely.'],
                    'fix_3' => ['Fix step 3 (may be empty)', 'Make the unsubscribe link easy to find.'],
                    'fix_4' => ['Fix step 4 (may be empty)', ''],
                    'fix_5' => ['Fix step 5 (may be empty)', ''],
                    'health_url' => ['Account health page', 'https://sendscape.ai/user/health'],
                    'docs_url' => ['The rule that applies', 'https://sendscape.ai/policies/sending-health#complaint-rate'],
                    'policy_url' => ['Enforcement & Appeals policy', 'https://sendscape.ai/policies/enforcement'],
                    'restricted_at' => ['When it happened', '16 Nov 2026, 02:42 (Asia/Kuala_Lumpur)'],
                    'overview_url' => ['Dashboard overview', 'https://sendscape.ai/user'],
                    'suppressions_url' => ['Suppressions page', 'https://sendscape.ai/user/suppressions'],
                    'bounces_url' => ['Bounced addresses', 'https://sendscape.ai/user/suppressions?tab=bounced'],
                ],
            ],
            'account.resumed' => [
                'category' => 'account', 'label' => 'Sending restored',
                'description' => 'A pause was lifted by an operator or automatically after 24 hours (an approved appeal sends "Appeal decided" instead). Carries the probation that follows. Says broadcasts stopped by the pause do not continue on their own.',
                'subject' => 'Sending is restored on your Sendscape account',
                'preheader' => 'The pause has been lifted - you can send again.',
                'can_disable' => false,
                'vars' => $user + [
                    'stopped_broadcasts' => ['Broadcasts stopped by the pause (may be empty)', '2'],
                    'overview_url' => ['Dashboard overview', 'https://sendscape.ai/user'],
                    'broadcasts_url' => ['Broadcasts page', 'https://sendscape.ai/user/broadcasts'],
                    'health_url' => ['Account health page', 'https://sendscape.ai/user/health'],
                    'probation_until' => ['Probation end date (may be empty)', '15 Nov 2026'],
                    'probation_daily_limit' => ['Daily cap during probation (may be empty)', '1,250'],
                    'chances_left' => ['Further pauses that still lift by themselves (may be empty)', '2'],
                ],
            ],
            'account.suspended' => [
                'category' => 'account', 'label' => 'Account suspended',
                'description' => 'The account was suspended. Carries the reason and the appeal button.',
                'subject' => 'Your Sendscape account is suspended',
                'preheader' => 'Here is why, and how to appeal.',
                'can_disable' => false,
                'vars' => $user + [
                    'reason' => ['Why it was suspended', 'Repeated phishing content after a previous pause.'],
                    'explanation' => ['Plain-language explanation', 'Recipients reported your email as spam more often than allowed in the last 24 hours.'],
                    'metric_label' => ['Triggering metric (may be empty)', 'Complaint rate (last 24h)'],
                    'metric_value' => ['Its value (may be empty)', '0.14%'],
                    'metric_limit' => ['The limit (may be empty)', '0.1%'],
                    'fix_1' => ['Fix step 1 (may be empty)', 'Stop sending to anyone who did not explicitly ask to hear from you.'],
                    'fix_2' => ['Fix step 2 (may be empty)', 'Remove purchased, rented, scraped or old lists entirely.'],
                    'fix_3' => ['Fix step 3 (may be empty)', 'Make the unsubscribe link easy to find.'],
                    'fix_4' => ['Fix step 4 (may be empty)', ''],
                    'fix_5' => ['Fix step 5 (may be empty)', ''],
                    'appeal_url' => ['Appeal form', 'https://sendscape.ai/user/appeals/new?restriction=12'],
                    'health_url' => ['Account health page', 'https://sendscape.ai/user/health'],
                    'docs_url' => ['The rule that applies', 'https://sendscape.ai/policies/sending-health#complaint-rate'],
                    'policy_url' => ['Enforcement & Appeals policy', 'https://sendscape.ai/policies/enforcement'],
                    'restricted_at' => ['When it happened', '13 Nov 2026, 14:05 (UTC)'],
                    'login_url' => ['Sign-in page', 'https://sendscape.ai/login'],
                    'domain_release_on' => ['Date the sending domains are disconnected unless an appeal is open (may be empty)', '20 Nov 2026'],
                    'domain_release_days' => ['Grace period in days', '7'],
                ],
            ],
            'appeal.received' => [
                'category' => 'account', 'label' => 'Appeal received',
                'description' => 'Confirms an appeal was submitted, with its reference.',
                'subject' => 'We received your appeal {{reference}}',
                'preheader' => 'We aim to reply within {{response_days}} business days.',
                'can_disable' => false,
                'vars' => $user + [
                    'reference' => ['Appeal reference', 'APL-7K3Q9X'],
                    'response_days' => ['Target response time in business days', '2'],
                    'appeal_url' => ['The appeal page', 'https://sendscape.ai/user/appeals/5'],
                ],
            ],
            'appeal.needs_info' => [
                'category' => 'account', 'label' => 'Appeal: more information needed',
                'description' => 'The reviewer asked the customer a question on their appeal.',
                'subject' => 'Question about your appeal {{reference}}',
                'preheader' => 'Reply from the appeal page to continue the review.',
                'can_disable' => false,
                'vars' => $user + [
                    'reference' => ['Appeal reference', 'APL-7K3Q9X'],
                    'message' => ['The question from the reviewer', 'How did the recipients on this list sign up?'],
                    'appeal_url' => ['The appeal page', 'https://sendscape.ai/user/appeals/5'],
                ],
            ],
            'appeal.decided' => [
                'category' => 'account', 'label' => 'Appeal decided',
                'description' => 'The appeal was approved (restriction lifted) or rejected.',
                'subject' => 'Your appeal {{reference}}: {{decision}}',
                'preheader' => 'The decision on your appeal.',
                'can_disable' => false,
                'vars' => $user + [
                    'reference' => ['Appeal reference', 'APL-7K3Q9X'],
                    'decision' => ['"approved" or "not approved"', 'approved'],
                    'approved' => ['"1" when approved, empty when rejected', '1'],
                    'decision_reason' => ['Note from the reviewer (may be empty)', 'Thanks for cleaning the list. Please keep using double opt-in.'],
                    'probation_limit' => ['Probation daily limit (may be empty)', '500'],
                    'probation_until' => ['Probation end date (may be empty)', '27 Nov 2026'],
                    'can_retry' => ['"1" when a new appeal is allowed later', ''],
                    'retry_after' => ['Earliest date for a new appeal (may be empty)', '20 Nov 2026'],
                    'appeal_url' => ['The appeal page', 'https://sendscape.ai/user/appeals/5'],
                ],
            ],
            'policy.updated' => [
                'category' => 'account', 'label' => 'Policy updated',
                'description' => 'Notice to every customer that a policy (Terms, Acceptable Use, Sending Rules, Enforcement) changed.',
                'subject' => 'We updated our {{policy_name}}',
                'preheader' => 'Effective {{effective_date}}.',
                'can_disable' => false,
                'vars' => $user + [
                    'policy_name' => ['Policy name', 'Acceptable Use Policy'],
                    'version' => ['Version', '2026-11-13'],
                    'effective_date' => ['Effective date', '13 Nov 2026'],
                    'summary' => ['What changed', 'Clearer rules on purchased lists and the new appeal process.'],
                    'policy_url' => ['The policy page', 'https://sendscape.ai/policies/acceptable-use'],
                ],
            ],

            'policies.updated' => [
                'category' => 'account', 'label' => 'Policies updated',
                'description' => 'One notice listing every policy in an announcement (Terms, Acceptable Use, Sending Rules, Enforcement). Customers can turn these off in Settings; they then see a dashboard notice instead.',
                'subject' => 'We updated {{policy_names}}',
                'preheader' => 'Effective {{effective_date}}.',
                'can_disable' => false,
                'vars' => $user + [
                    'policy_names' => ['Policy names, joined', 'our Terms of Service and Acceptable Use Policy'],
                    'policy_list' => ['Linked list of the policies (HTML)', '<ul><li><a href="https://sendscape.ai/terms">Terms of Service</a> - effective 7 Dec 2026</li></ul>', true],
                    'effective_date' => ['Effective date (the latest one)', '7 Dec 2026'],
                    'summary' => ['What changed', 'Clearer rules on rate limits and a new Data Processing Agreement.'],
                    'preferences_url' => ['Page to stop these emails', 'https://sendscape.ai/email-preferences/usr_sample?topic=policy-updates'],
                ],
            ],

            // ---- Security -----------------------------------------------
            'security.password_reset' => [
                'category' => 'security', 'label' => 'Password reset',
                'description' => 'A password reset link the user asked for.',
                'subject' => 'Reset your Sendscape password',
                'preheader' => 'This link works once and expires in {{expires_minutes}} minutes.',
                'can_disable' => false,
                'vars' => $user + [
                    'reset_url' => ['One-time reset link', 'https://sendscape.ai/reset-password?token=sample'],
                    'expires_minutes' => ['Minutes until the link expires', '60'],
                ],
            ],
            'security.password_changed' => self::security('Password changed', 'Your Sendscape password was changed', $security + [
                'mcp_apps' => ['AI assistants disconnected by the change (may be empty)', 'Claude, Cursor'],
            ]),
            'security.new_device_signin' => self::security('New device sign-in', 'New sign-in to your Sendscape account', $security),
            'security.api_key_created' => self::security('API key created', 'A new API key was created', $security),
            'security.api_key_revoked' => self::security('API key revoked', 'An API key was revoked', $security),
            'security.smtp_credential_created' => self::security('SMTP credentials created', 'New SMTP credentials were created', $security),
            'security.mcp_connected' => self::security('AI assistant connected', 'An AI assistant was connected', $security),
            'security.two_factor_enabled' => self::security('Two-factor turned on', 'Two-factor authentication is on', $security),
            'security.two_factor_disabled' => self::security('Two-factor turned off', 'Two-factor authentication was turned off', $security),
            'security.two_factor_locked' => self::security('Two-factor sign-in locked', 'Repeated wrong two-factor codes on your account', $security),
            'security.two_factor_codes_regenerated' => self::security('Recovery codes replaced', 'Your recovery codes were replaced', $security),
            'security.two_factor_codes_viewed' => self::security('Recovery codes viewed', 'Your recovery codes were viewed', $security),

            // ---- Sending ------------------------------------------------
            'reputation.warning' => [
                'category' => 'sending', 'label' => 'Reputation warning',
                'description' => 'Bounce or complaint rate has reached half of the published limit, in the last 24 hours or since the last lift (over it, the account goes under review, or pauses while on probation).',
                'subject' => 'Your {{metric}} rate is climbing',
                'preheader' => 'Currently {{rate_percent}}% - the limit is {{limit_percent}}%.',
                'can_disable' => true,
                'vars' => $user + [
                    'metric' => ['"bounce" or "complaint"', 'bounce'],
                    'rate_percent' => ['Current rate (%)', '2.6'],
                    'limit_percent' => ['Published limit (%) - over it the account goes under review', '4'],
                    'overview_url' => ['Dashboard overview', 'https://sendscape.ai/user'],
                    'remaining' => ['How many more at the same volume cross the limit (may be empty)', '3'],
                    'noun' => ['"spam complaint(s)" or "hard bounce(s)"', 'hard bounces'],
                    'window' => ['Which numbers: "the last 24 hours" or "your sending history" (may be empty)', 'the last 24 hours'],
                    'probation' => ['"1" while on probation - the limit then pauses sending (may be empty)', ''],
                    'health_url' => ['Account health page', 'https://sendscape.ai/user/health'],
                ],
            ],
            'quota.warning' => self::quota('Quota 80% used', 'You have used 80% of your monthly email limit', 'Sending stops when the limit is reached.'),
            'quota.month_exhausted' => self::quota('Monthly quota used up', 'Your monthly email limit is used up', 'Sending is paused until your limit resets.'),
            'quota.day_exhausted' => self::quota('Daily quota used up', 'Your daily email limit is used up', 'Sending resumes automatically at midnight.'),
            'domain.verified' => [
                'category' => 'sending', 'label' => 'Domain verified',
                'description' => 'A sending domain passed DNS verification.',
                'subject' => '{{domain}} is verified and ready to send',
                'preheader' => 'You can send from any address on {{domain}} now.',
                'can_disable' => true,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'mail.example.com'],
                    'domain_url' => ['Domain page', 'https://sendscape.ai/user/domains/12'],
                ],
            ],
            'domain.failed' => [
                'category' => 'sending', 'label' => 'Domain verification failed',
                'description' => 'A sending domain failed DNS verification.',
                'subject' => 'We could not verify {{domain}}',
                'preheader' => 'The DKIM records did not resolve - here is how to fix it.',
                'can_disable' => true,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'mail.example.com'],
                    'domain_url' => ['Domain page', 'https://sendscape.ai/user/domains/12'],
                    'delete_on' => ['Date it is auto-removed if still unverified (may be empty)', '20 Nov 2026'],
                ],
            ],
            'domain.expiring' => [
                'category' => 'sending', 'label' => 'Unverified domain expiring',
                'description' => 'An unverified domain will be removed automatically in a few days.',
                'subject' => 'Verify {{domain}} by {{delete_on}} or it will be removed',
                'preheader' => 'Unverified domains are removed automatically after a set period.',
                'can_disable' => true,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'example.com'],
                    'delete_on' => ['Removal date', '20 Nov 2026'],
                    'days_left' => ['Days until removal', '3'],
                    'domain_url' => ['Domain page', 'https://sendscape.ai/user/domains/12'],
                ],
            ],
            'domain.region_moved' => [
                'category' => 'sending', 'label' => 'Domain moved to another region',
                'description' => 'An operator moved a domain to another sending region; the customer must update its DNS records.',
                'subject' => 'Action needed: update the DNS records for {{domain}}',
                'preheader' => 'Sending resumes as soon as the new records are live.',
                'can_disable' => false,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'example.com'],
                    'from_region' => ['Old region', 'North Virginia'],
                    'to_region' => ['New region', 'Singapore'],
                    'domain_url' => ['Domain page', 'https://sendscape.ai/user/domains/12'],
                ],
            ],
            'fast_lane.approved' => [
                'category' => 'sending', 'label' => 'Fast lane approved',
                'description' => 'An operator approved a fast lane request for a sending domain.',
                'subject' => 'Fast lane is on for {{domain}}',
                'preheader' => 'Mail from {{domain}} now goes out as fast as your plan allows.',
                'can_disable' => false,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'example.com'],
                    'note' => ['Optional note from the reviewer (may be empty)', 'Welcome aboard.'],
                    'domain_url' => ['Domain page', 'https://sendscape.ai/user/domains/12'],
                ],
            ],
            'fast_lane.rejected' => [
                'category' => 'sending', 'label' => 'Fast lane not approved',
                'description' => 'An operator rejected a fast lane request for a sending domain.',
                'subject' => 'Your fast lane request for {{domain}}',
                'preheader' => 'We could not approve it this time - here is why.',
                'can_disable' => false,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'example.com'],
                    'note' => ['Why it was not approved', 'Please add a working unsubscribe link.'],
                    'domain_url' => ['Domain page', 'https://sendscape.ai/user/domains/12'],
                ],
            ],
            'fast_lane.revoked' => [
                'category' => 'sending', 'label' => 'Fast lane switched off',
                'description' => 'Sendscape support switched fast lane off for a domain. Automatic switch-offs (review, pause, suspension) send no email.',
                'subject' => 'Fast lane is off for {{domain}}',
                'preheader' => 'Your account is fine and your mail still sends, at the normal pace.',
                'can_disable' => false,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'example.com'],
                    'note' => ['Why it was switched off', 'Switched off by Sendscape support.'],
                    'domain_url' => ['Domain page', 'https://sendscape.ai/user/domains/12'],
                ],
            ],
            'domain.removed' => [
                'category' => 'sending', 'label' => 'Unverified domain removed',
                'description' => 'An unverified domain reached its deadline and was removed automatically.',
                'subject' => 'We removed {{domain}} because it was not verified',
                'preheader' => 'You can add it again at any time.',
                'can_disable' => true,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'domain' => ['The domain', 'example.com'],
                    'days' => ['Days it had to verify', '14'],
                    'domains_url' => ['Domains page', 'https://sendscape.ai/user/domains'],
                ],
            ],
            'broadcast.finished' => [
                'category' => 'sending', 'label' => 'Broadcast finished',
                'description' => 'A broadcast reached every recipient.',
                'subject' => 'Your broadcast "{{broadcast_subject}}" has finished sending',
                'preheader' => '{{sent}} emails sent. Delivery results are arriving now.',
                'can_disable' => true,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'broadcast_subject' => ['The broadcast subject', 'October product update'],
                    'sent' => ['Emails sent', '4,812'],
                    'failed' => ['Emails that failed', '3'],
                    'has_failures' => ['"1" when any failed, else empty', '1'],
                    'broadcast_url' => ['Broadcast results page', 'https://sendscape.ai/user/broadcasts/7'],
                ],
            ],
            'broadcast.failed' => [
                'category' => 'sending', 'label' => 'Broadcast could not be sent',
                'description' => 'A broadcast stopped before reaching any recipient.',
                'subject' => 'Your broadcast "{{broadcast_subject}}" could not be sent',
                'preheader' => 'Nothing went out. Fix the cause and send it again.',
                'can_disable' => true,
                'vars' => [
                    'user_name' => ['Recipient name', 'Alex Tan'],
                    'broadcast_subject' => ['The broadcast subject', 'October product update'],
                    'error' => ['Why it stopped', 'The sending domain is no longer verified.'],
                    'broadcast_url' => ['Broadcast page', 'https://sendscape.ai/user/broadcasts/7'],
                ],
            ],
            'webhooks.endpoint_disabled' => [
                'category' => 'sending', 'label' => 'Webhook endpoint disabled',
                'description' => 'A customer webhook endpoint failed too many times in a row.',
                'subject' => 'A webhook endpoint was disabled',
                'preheader' => 'We stopped delivering events to {{endpoint_url}}.',
                'can_disable' => true,
                'vars' => $user + [
                    'endpoint_url' => ['The endpoint URL', 'https://api.example.com/hooks/sendscape'],
                    'failures' => ['Consecutive failures before disabling', '50'],
                    'webhooks_url' => ['Webhooks page', 'https://sendscape.ai/user/webhooks'],
                ],
            ],
            'digest.monthly_usage' => [
                'category' => 'sending', 'label' => 'Monthly usage digest',
                'description' => 'Sending summary for the billing month that just ended.',
                'subject' => 'Your Sendscape usage for {{period_month}}',
                'preheader' => '{{sent}} emails sent, {{delivery_rate}} delivered.',
                'can_disable' => true,
                'vars' => $user + [
                    'period_month' => ['Month the period started in', 'Sep 2026'],
                    'period_label' => ['Date range', '15 Sep - 14 Oct 2026'],
                    'sent' => ['Emails sent', '12,480'],
                    'delivered' => ['Delivered', '12,301'],
                    'delivery_rate' => ['Delivery rate', '98.57%'],
                    'bounced' => ['Bounced', '142'],
                    'bounce_rate' => ['Bounce rate', '1.14%'],
                    'complained' => ['Complaints', '2'],
                    'complaint_rate' => ['Complaint rate', '0.02%'],
                    'top_domain' => ['Busiest sending domain (may be empty)', 'mail.example.com'],
                    'quota_used' => ['Monthly quota used', '12,480'],
                    'quota_limit' => ['Monthly quota', '50,000'],
                    'high_rates' => ['"1" when bounce/complaint rate is high, else empty', ''],
                    'overview_url' => ['Dashboard overview', 'https://sendscape.ai/user'],
                ],
            ],

            // ---- Team ---------------------------------------------------
            'team.invitation' => [
                'category' => 'team', 'label' => 'Team invitation',
                'description' => 'Someone was invited to join an account.',
                'subject' => '{{inviter_name}} invited you to {{account_name}} on Sendscape',
                'preheader' => 'Accept before {{expires_on}}.',
                'can_disable' => false,
                'vars' => [
                    'inviter_name' => ['Who sent the invite', 'Alex Tan'],
                    'account_name' => ['Account being joined', 'Acme Inc'],
                    'role' => ['Role offered', 'viewer'],
                    'is_viewer' => ['"1" when the role is viewer, else empty', '1'],
                    'invite_email' => ['Address invited', 'sam@example.com'],
                    'accept_url' => ['Accept link', 'https://sendscape.ai/invite/sample'],
                    'expires_on' => ['Link expiry date', '05 Nov 2026'],
                ],
            ],

            // ---- Product news -------------------------------------------
            'news.announcement' => [
                'category' => 'news', 'label' => 'Announcement wrapper',
                'description' => 'Wraps every product announcement composed in Announcements. {{body}} is the announcement itself.',
                'subject' => '{{subject}}',
                'preheader' => '',
                'can_disable' => false,
                'vars' => $user + [
                    'subject' => ['The announcement subject', 'What is new in October'],
                    'body' => ['The announcement body (HTML)', '<h1>What is new in October</h1><p>Scheduled broadcasts, segments and more.</p>', true],
                ],
            ],

            // ---- Internal -----------------------------------------------
            'internal.appeal_submitted' => [
                'category' => 'internal', 'label' => 'New appeal',
                'description' => 'Sent to the Trust & Safety inbox when a customer submits an appeal.',
                'subject' => '[Appeal {{reference}}] {{account_email}}',
                'preheader' => 'A customer appealed a {{restriction}}.',
                'can_disable' => true,
                'vars' => [
                    'reference' => ['Appeal reference', 'APL-7K3Q9X'],
                    'account_email' => ['Account email', 'owner@acme.example'],
                    'account_id' => ['Account id', '42'],
                    'restriction' => ['What is being appealed', 'pause (reputation)'],
                    'health_status' => ['Account health now', 'paused'],
                    'cause' => ['The explanation from the customer', 'We imported an old list by mistake and have removed it.'],
                    'submitted_at' => ['When', '13 Nov 2026, 14:05'],
                    'review_url' => ['Review page', 'https://sendscape.ai/superadmin/appeals/5'],
                ],
            ],
            'internal.appeal_replied' => [
                'category' => 'internal', 'label' => 'Appeal reply',
                'description' => 'Sent to the Trust & Safety inbox when a customer replies on an open appeal.',
                'subject' => '[Appeal {{reference}}] Reply from {{account_email}}',
                'preheader' => 'The customer answered on their appeal.',
                'can_disable' => true,
                'vars' => [
                    'reference' => ['Appeal reference', 'APL-7K3Q9X'],
                    'account_email' => ['Account email', 'owner@acme.example'],
                    'account_id' => ['Account id', '42'],
                    'message' => ['What the customer wrote', 'Here is the signup form our contacts used.'],
                    'review_url' => ['Review page', 'https://sendscape.ai/superadmin/appeals/5'],
                ],
            ],
        ];
    }

    public static function exists(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    public static function get(string $key): array
    {
        $def = self::all()[$key] ?? throw new InvalidArgumentException("Unknown platform email template [{$key}].");

        return $def + ['key' => $key];
    }

    /** The shipped default body. */
    public static function defaultHtml(string $key): string
    {
        self::get($key);
        $path = isset(self::$extraDirs[$key])
            ? self::$extraDirs[$key]."/{$key}.html"
            : resource_path("mail-templates/{$key}.html");

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** Variable names that hold HTML and are inserted unescaped. */
    public static function rawVars(string $key): array
    {
        return array_keys(array_filter(self::get($key)['vars'], fn ($v) => ($v[2] ?? false) === true));
    }

    /** name => sample, template vars plus the globals. */
    public static function samples(string $key): array
    {
        $out = [];
        foreach (self::GLOBAL_VARS + self::get($key)['vars'] as $name => $meta) {
            $out[$name] = $meta[1];
        }

        return $out;
    }

    private static function security(string $label, string $subject, array $vars): array
    {
        return [
            'category' => 'security', 'label' => $label,
            'description' => 'Security alert. Always sent; the user cannot turn it off.',
            'subject' => $subject,
            'preheader' => 'If this was you, there is nothing to do.',
            'can_disable' => false,
            'vars' => $vars,
        ];
    }

    private static function quota(string $label, string $subject, string $preheader): array
    {
        return [
            'category' => 'sending', 'label' => $label,
            'description' => 'Transactional sending quota alert.',
            'subject' => $subject,
            'preheader' => $preheader,
            'can_disable' => true,
            'vars' => [
                'user_name' => ['Recipient name', 'Alex Tan'],
                'used' => ['Emails used', '40,120'],
                'limit' => ['The limit', '50,000'],
                'usage_url' => ['Usage page', 'https://example.com/user'],
                'billing_url' => ['Same link as usage_url (older name)', 'https://example.com/user'],
            ],
        ];
    }
}
