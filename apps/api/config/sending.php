<?php

/*
|--------------------------------------------------------------------------
| Sending controls (2026-12-05)
|--------------------------------------------------------------------------
| No warm-up and no probation (owner decision, Resend's model): accounts
| send at their plan limits; big broadcasts go out in staged waves
| (config/marketing.php 'staged').
*/

return [
    /*
    | Pay-as-you-go cap (Resend's model): extra-email blocks stop at this %
    | of the monthly quota. Admins pick 100-1000 in steps of 100.
    */
    'overage_cap' => [
        'default' => 400,
        'min' => 100,
        'max' => 1000,
        'step' => 100,
    ],

    /*
    | Domain disable (Mailgun's model, 2026-12-05): one sending domain stops on
    | its OWN rates over the last `window_hours`, before the account-wide rules
    | pause everything. Rates are Mailgun's AUP lines; the floors keep a single
    | bad address from disabling a small domain.
    */
    'domain_disable' => [
        'window_hours' => 24,
        'min_sent' => (int) env('DOMAIN_DISABLE_MIN_SENT', 100),
        'bounce_rate' => (float) env('DOMAIN_DISABLE_BOUNCE_RATE', 0.05),
        'min_bounces' => (int) env('DOMAIN_DISABLE_MIN_BOUNCES', 10),
        'complaint_rate' => (float) env('DOMAIN_DISABLE_COMPLAINT_RATE', 0.0008),
        'min_complaints' => (int) env('DOMAIN_DISABLE_MIN_COMPLAINTS', 3),
    ],

    /*
    | Region-wide reputation alert (platform:region-reputation): every
    | customer in one SES region together, last 24 hours. AWS judges the
    | account per region, so this is the number that gets us restricted.
    */
    'region_alert' => [
        'min_sent' => 100,
        'bounce_rate' => 0.03,
        'complaint_rate' => 0.0005,
    ],
];
