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

];
