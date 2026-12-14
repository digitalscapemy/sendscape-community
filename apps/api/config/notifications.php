<?php

/*
 * The single source of truth for platform -> customer email.
 *
 * Every send goes through App\Services\PlatformMailer, which looks the event
 * up here. An unknown key throws, so a typo fails loudly in a test instead of
 * silently not mailing.
 *
 * category: which toggle on the Settings page governs the event.
 *   operational  - default ON,  suppressible
 *   security     - ALWAYS sent, no column, no toggle (locked row in the UI)
 *   product_news - default OFF, explicit opt-in (PDPA 2024 + CAN-SPAM)
 *   usage_digest - default ON,  suppressible
 *   policy_updates - default ON, suppressible; whoever turns it off is told
 *                  by the dashboard notice instead (PolicyNotices)
 *
 * always: true means no preference can suppress it. Reserved for mail we are
 * contractually or operationally obliged to send - receipts, plan changes,
 * security alerts, and the account-paused notice. A toggle that could silence
 * "your sending has stopped" would be a bug, not a feature.
 */

return [
    'from' => [
        'platform' => env('MAIL_FROM_ADDRESS', 'noreply@'.(parse_url((string) env('FRONTEND_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost')),

        // A separate identity for marketing mail, so newsletter engagement can
        // never drag transactional deliverability. Same verified domain as
        // the site, so no new sending setup.
        'newsletter' => env('MAIL_NEWSLETTER_FROM', 'news@'.(parse_url((string) env('FRONTEND_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost')),
    ],

    // Warn at 80% of the effective monthly limit.
    'quota_warning_at' => 0.8,

    // Early reputation warning at half the AWS limit, so the customer hears
    // about it before SuppressionService pulls the kill switch.
    'reputation_warning_factor' => 0.5,

    'events' => [
        // --- Operational -------------------------------------------------
        'quota.month.warning' => ['category' => 'operational', 'always' => false],
        'quota.month.exhausted' => ['category' => 'operational', 'always' => false],
        'quota.day.exhausted' => ['category' => 'operational', 'always' => false],
        'domain.verified' => ['category' => 'operational', 'always' => false],
        'domain.failed' => ['category' => 'operational', 'always' => false],
        // Always: a resource is about to disappear / just did. A toggle that
        // could silence "we are removing your domain" would be a bug.
        'domain.expiring' => ['category' => 'operational', 'always' => true],
        'domain.removed' => ['category' => 'operational', 'always' => true],
        'domain.region_moved' => ['category' => 'operational', 'always' => true],
        // A decision on something the customer asked for, or a change to how
        // their mail is sent: never silenceable.
        'fast_lane.approved' => ['category' => 'operational', 'always' => true],
        'fast_lane.rejected' => ['category' => 'operational', 'always' => true],
        'fast_lane.revoked' => ['category' => 'operational', 'always' => true],
        'reputation.warning' => ['category' => 'operational', 'always' => false],
        'broadcast.finished' => ['category' => 'operational', 'always' => false],
        'webhooks.endpoint_disabled' => ['category' => 'operational', 'always' => false],

        // Operational by category, but UNCONDITIONAL: the kill switch is
        // silent to the customer today, and someone whose sending has stopped
        // must be told. Service status, not marketing.
        'account.paused' => ['category' => 'operational', 'always' => true],
        // Over the published limit: sending continues, but the customer must
        // hear what to fix before an operator decides on a pause.
        'account.review' => ['category' => 'operational', 'always' => true],
        // Written by hand by an operator (a warning, a request): never opt-out.
        'account.operator_message' => ['category' => 'operational', 'always' => true],
        'account.suspended' => ['category' => 'operational', 'always' => true],
        // The other half of account.paused: someone told sending stopped
        // must be told it is back, or they keep waiting.
        'account.resumed' => ['category' => 'operational', 'always' => true],

        // Appeals: the customer asked us something and is waiting on the
        // answer. Never suppressible.
        'appeal.received' => ['category' => 'operational', 'always' => true],
        'appeal.needs_info' => ['category' => 'operational', 'always' => true],
        'appeal.decided' => ['category' => 'operational', 'always' => true],

        // A change to the terms of the account. A legal notice, not news.
        'policy.updated' => ['category' => 'operational', 'always' => true],
        // What PolicyAnnouncer sends now: ONE email listing every policy in
        // the announcement. Suppressible - the dashboard notice backs it up.
        'policies.updated' => ['category' => 'policy_updates', 'always' => false],

        // --- Security (always, no toggle) --------------------------------
        'security.password_changed' => ['category' => 'security', 'always' => true],
        'security.new_device_signin' => ['category' => 'security', 'always' => true],
        'security.api_key_created' => ['category' => 'security', 'always' => true],
        'security.api_key_revoked' => ['category' => 'security', 'always' => true],
        'security.smtp_credential_created' => ['category' => 'security', 'always' => true],
        'security.mcp_connected' => ['category' => 'security', 'always' => true],
        'security.two_factor_enabled' => ['category' => 'security', 'always' => true],
        'security.two_factor_disabled' => ['category' => 'security', 'always' => true],
        'security.two_factor_locked' => ['category' => 'security', 'always' => true],
        'security.two_factor_codes_regenerated' => ['category' => 'security', 'always' => true],
        'security.two_factor_codes_viewed' => ['category' => 'security', 'always' => true],
        // The reset link itself. Security-class so no preference can hide it.
        'security.password_reset' => ['category' => 'security', 'always' => true],

        // --- Product news (opt-in) ---------------------------------------
        'news.announcement' => ['category' => 'product_news', 'always' => false],

        // An operator previewing their own draft. `always` and undeduped on
        // purpose: a test send must work even when the operator has product
        // news switched off for their own account, and must not consume the
        // once-per-announcement claim that their real copy needs.
        'news.announcement_test' => ['category' => 'operational', 'always' => true],

        // --- Usage digest -------------------------------------------------
        'digest.monthly_usage' => ['category' => 'usage_digest', 'always' => false],

        // --- Account lifecycle (always) -----------------------------------
        'account.welcome' => ['category' => 'operational', 'always' => true],
        // The welcome mail carries the first verification link; this is the
        // "send it again" copy. Deduped per hour by the caller.
        'account.verify_email' => ['category' => 'operational', 'always' => true],
    ],
];
