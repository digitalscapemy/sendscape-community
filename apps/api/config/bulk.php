<?php

/*
| Bulk guard (2026-12-06, owner decision): list-shaped traffic through the
| transactional doors - the same subject to many people in a few minutes.
| Broadcasts have their own waves (config/marketing.php `staged`); these are
| the API, MCP, SMTP and automation sends that used to go round them.
|
| Phase 1 (everyone): sends:bulk-watch spots a blast and alerts the operator
| (Slack + superadmin > Bulk sends). Phase 2 (accounts that are neither fast
| lane nor proven): SendCore spots it as it happens and the rest of that
| blast goes out in the broadcast waves - queued, never refused - so a bad
| list is held after 50, not after 5,000. One-off mail (codes, receipts)
| never matches.
*/

return [
    'enabled' => env('BULK_GUARD_ENABLED', true),

    'channels' => ['api', 'mcp', 'smtp', 'automation'],

    // Recipients within the window that make a blast: with one subject, or
    // across the whole account (subjects that change per message).
    'window_minutes' => (int) env('BULK_WINDOW_MINUTES', 10),
    'subject_threshold' => (int) env('BULK_SUBJECT_THRESHOLD', 200),
    'account_threshold' => (int) env('BULK_ACCOUNT_THRESHOLD', 1000),

    // A stream with no matching send for this long is over.
    'idle_minutes' => (int) env('BULK_IDLE_MINUTES', 30),

    // A proven account is watched, never staged: this much real mail with
    // rates this clean.
    'proven' => [
        'min_sent' => (int) env('BULK_PROVEN_MIN_SENT', 5000),
        'max_bounce_rate' => (float) env('BULK_PROVEN_MAX_BOUNCE_RATE', 0.02),
        'max_complaint_rate' => (float) env('BULK_PROVEN_MAX_COMPLAINT_RATE', 0.0005),
    ],

    // How long a queued send waits before asking again while its stream is
    // held for an operator.
    'held_retry_seconds' => 300,
];
