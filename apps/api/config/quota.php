<?php

/*
|--------------------------------------------------------------------------
| Sending allowances (self-hosted)
|--------------------------------------------------------------------------
| What a new account starts with. The instance admin can change any
| account's limits afterwards. Leave a value empty to keep the built-in
| default for that column. The daily cap is a safety rail against a runaway
| script or a leaked API key, so keep it finite even on your own server.
|
| Sendscape Cloud replaces these with its plan catalog.
*/

return [

    'defaults' => [
        'daily_limit' => env('SENDSCAPE_DAILY_LIMIT', 50000),
        'monthly_limit' => env('SENDSCAPE_MONTHLY_LIMIT', 1000000),
        'domain_limit' => env('SENDSCAPE_DOMAIN_LIMIT', 50),
        'seat_limit' => env('SENDSCAPE_SEAT_LIMIT', 25),
        'webhook_limit' => env('SENDSCAPE_WEBHOOK_LIMIT', 25),
        'contact_limit' => env('SENDSCAPE_CONTACT_LIMIT', 1000000),
    ],

    // Where quota emails send people: a dashboard path ('' = the overview,
    // which shows usage and limits).
    'usage_path' => '',

    // Days of send log, delivery timeline and received mail kept per account.
    'log_retention_days' => env('SENDSCAPE_LOG_RETENTION_DAYS', 30),

];
