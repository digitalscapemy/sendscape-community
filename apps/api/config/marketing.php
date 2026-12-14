<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Broadcast fan-out
    |--------------------------------------------------------------------------
    | Pacing is deliberately simple: one queue worker + a fixed delay between
    | sends. 100ms ~ 10/sec, safely under the SES account send rate. Chunk
    | size bounds each job run well inside the job timeout.
    */

    'send_delay_ms' => env('MARKETING_SEND_DELAY_MS', 100),
    'chunk_size' => env('MARKETING_CHUNK_SIZE', 200),

    // A chunk stops after this many seconds and chains the next one, even
    // with recipients left in it. A worker told to stop (deploy, restart)
    // finishes its current job first; keeping each job this short means it
    // finishes inside the container's stop grace period instead of being
    // killed mid-send. Throughput is unchanged: the next chunk starts at once.
    'chunk_seconds' => env('MARKETING_CHUNK_SECONDS', 8),

    // How long a broadcast may go without progress before broadcasts:reap
    // gives up on it. Before that the reaper restarts its job instead
    // (a worker that was down, a server restart), so the customer does not
    // have to send again.
    'reap_give_up_hours' => env('MARKETING_REAP_GIVE_UP_HOURS', 24),

    /*
    | Staged broadcasts (2026-12-05, owner decision). Every broadcast except a
    | fast-lane account's goes out in waves; after each wave the job waits
    | until `settled_ratio` of what was sent has a final status (delivered,
    | bounced, complained) - at least `min_wait_seconds`, at most
    | `max_wait_seconds` - then checks the rates so far. Over a rule the
    | broadcast PAUSES (remaining recipients stay pending) and the customer
    | resumes it after cleaning the list. After the last wave the rest goes
    | out in one run, still behind the bounce breaker below.
    |
    | `rules[i]` applies after wave i (cumulative since the start or the last
    | resume): pause on at least `min_bounces` hard bounces AND a rate at or
    | over `bounce_rate`. Early waves only stop on a clear signal - two old
    | addresses in 50 must not stop a clean list.
    */
    'staged' => [
        'enabled' => env('MARKETING_STAGED', true),
        'waves' => [50, 100, 200, 1000, 5000],
        'rules' => [
            ['min_bounces' => 5, 'bounce_rate' => 0.10],
            ['min_bounces' => 6, 'bounce_rate' => 0.04],
            ['min_bounces' => 6, 'bounce_rate' => 0.03],
            ['min_bounces' => 6, 'bounce_rate' => 0.03],
            ['min_bounces' => 6, 'bounce_rate' => 0.03],
        ],
        'complaint_rate' => 0.001,
        'min_complaints' => 2,
        'min_wait_seconds' => 120,
        'max_wait_seconds' => 900,
        'settled_ratio' => 0.9,
        'poll_seconds' => 30,
        // A customer may resume a paused broadcast this many times; after
        // that only support can (each resume re-opens the evidence window,
        // so unlimited resumes would leak a dirty list 50 at a time).
        'max_resumes' => 2,
    ],

    /*
    | Bounce breaker (2026-12-05): before each chunk, the broadcast's OWN
    | hard-bounce rate. Over `rate` on at least `min_sent` sends (and
    | `min_bounces` bounces) the rest of the list is skipped and the account
    | goes under review. Per broadcast on purpose: a customer with clean
    | transactional volume must not be able to dilute a dirty list.
    */
    'bounce_breaker' => [
        'min_sent' => env('MARKETING_BOUNCE_BREAKER_MIN_SENT', 100),
        'min_bounces' => env('MARKETING_BOUNCE_BREAKER_MIN_BOUNCES', 10),
        'rate' => env('MARKETING_BOUNCE_BREAKER_RATE', 0.08),
    ],

    /*
    |--------------------------------------------------------------------------
    | Contact import
    |--------------------------------------------------------------------------
    */

    'import_max_rows' => 500,

    /*
    |--------------------------------------------------------------------------
    | Free marketing tier
    |--------------------------------------------------------------------------
    | Industry-standard abuse rail: free-tier broadcast sends are capped per
    | calendar month (paid tiers are uncapped). 4x the free contact limit.
    */

    'free_plan' => [
        'monthly_send_cap' => env('MARKETING_FREE_SEND_CAP', 4000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Automations (2026-12-07, audit M10/M19)
    |--------------------------------------------------------------------------
    | daily_send_cap: per-account ceiling on automation emails per calendar
    | day (app timezone). Plan-aware: the effective ceiling is the larger of
    | this floor and the account's contact_limit - one automation email per
    | contact a day on average. A send over it waits for the next day; it is
    | never dropped. 0 = no ceiling.
    |
    | reentry_seconds: an event-triggered automation enrols a contact at most
    | once per this many seconds, and never while that contact already has an
    | active run of it (a burst or a feedback loop cannot fan out runs).
    */
    'automation' => [
        'daily_send_cap' => (int) env('AUTOMATION_DAILY_SEND_CAP', 2000),
        'reentry_seconds' => (int) env('AUTOMATION_REENTRY_SECONDS', 60),
    ],

];
