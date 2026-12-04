<?php

/*
 * Unverified sending domains are removed automatically.
 *
 * A domain that never verifies is clutter on the customer's list and an SES
 * identity held for nobody (SES never deletes a failed identity itself). So a
 * new or re-added domain gets a deadline (`domains.auto_delete_at`); verifying
 * clears it for good, and `domains:prune-unverified` removes whatever is still
 * unverified when the deadline passes - from the account AND from SES, through
 * the same DomainManager::remove() path as the Delete button.
 *
 * Once verified, a domain is never auto-removed, even if its DNS later breaks
 * and it drops back to pending.
 *
 * These three periods are DEFAULTS only: superadmin > Domain cleanup saves the
 * live values (App\Services\DomainLifecycle reads them, settings first). No env.
 *
 * unverified_ttl_days: days from add to removal. 0 switches the feature off
 *   (no new deadlines are set and the command does nothing).
 * unverified_warning_days: the "verify before {date}" warning email goes out
 *   this many days before removal.
 */
return [
    'unverified_ttl_days' => 14,

    'unverified_warning_days' => 3,

    /*
     * Suspended accounts give their SES identities back (domains:release-suspended).
     *
     * SES caps identities per account, and a suspended account's domains held
     * them for nobody. After `suspended_release_days` of suspension (with no
     * appeal still open) the identity is torn down; the domain row STAYS on
     * the account, marked released. If the suspension is lifted, the next
     * "Check status" re-creates the identity with fresh DKIM keys, so the
     * customer updates the three DKIM CNAMEs once.
     *
     * suspended_release_days: grace period. 0 switches the sweep off.
     * suspended_release_block: also put VERIFIED released domains on the
     *   sending blocklist, so the same person cannot re-verify them from a new
     *   account. Removed automatically when the suspension is lifted.
     * suspended_release_batch: domains per run (SES identity APIs are slow
     *   and rate-limited; the hourly run works through a backlog).
     * ses_identity_warn_at: log a warning when live identities pass this
     *   (SES default cap is 10,000 per region).
     */
    'suspended_release_days' => 7,

    'suspended_release_block' => (bool) env('DOMAIN_SUSPENDED_RELEASE_BLOCK', true),

    'suspended_release_batch' => (int) env('DOMAIN_SUSPENDED_RELEASE_BATCH', 100),

    'ses_identity_warn_at' => (int) env('SES_IDENTITY_WARN_AT', 8000),
];
