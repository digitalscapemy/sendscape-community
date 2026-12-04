<?php

/*
 * The customer-facing policies and the version currently in force.
 *
 * A version is the effective date of the text (YYYY-MM-DD). Bump it whenever
 * the wording of that page changes in a way that matters, then run
 * `php artisan policy:announce {key}` (or use superadmin > Policies) so every
 * customer is told. Every acceptance row stores the version that was current
 * when the box was ticked - that is what ties a customer to a specific text
 * in a later dispute.
 *
 * `path` is the public page on the frontend (pages/legal/*).
 */

return [
    'policies' => [
        'terms' => [
            'name' => 'Terms of Service',
            'version' => '2026-11-13',
            'path' => '/terms',
        ],
        'aup' => [
            'name' => 'Acceptable Use Policy',
            'version' => '2026-11-13',
            'path' => '/policies/acceptable-use',
        ],
        'sending' => [
            'name' => 'Sending Rules & Health Metrics',
            'version' => '2026-11-13',
            'path' => '/policies/sending-health',
        ],
        'enforcement' => [
            'name' => 'Enforcement & Appeals Policy',
            'version' => '2026-11-13',
            'path' => '/policies/enforcement',
        ],
    ],

    // What a customer agrees to at each checkpoint.
    'required' => [
        'register' => ['terms', 'aup'],
        'domain_add' => ['aup', 'sending', 'enforcement'],
    ],

    // Appeals.
    'appeals' => [
        // One open appeal per restriction; after a rejection the customer
        // waits this long before trying again, and gets this many tries.
        'cooldown_days' => 7,
        'max_per_restriction' => 3,
        // Shown on the Enforcement page and in the confirmation email.
        'target_response_business_days' => 2,
    ],
];
