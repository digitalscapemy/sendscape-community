<?php

/*
| Who this instance is, as customers see it. Every value is optional: left
| empty, it is derived from FRONTEND_URL's host (App\Support\Brand), so an
| instance at https://mail.example.com gets support@mail.example.com,
| sandbox.mail.example.com and smtp.mail.example.com without extra setup.
*/

return [

    // Product name in emails, the API root and provider-error rewrites.
    'name' => env('BRAND_NAME', 'Sendscape'),

    // Where customers are told to write (error messages, emails).
    'support_email' => env('SUPPORT_EMAIL'),

    // Reserved test domain: delivered@, bounced@, complained@ and
    // suppressed@ under it are simulated and never leave the server.
    'sandbox_domain' => env('SANDBOX_DOMAIN'),

    // Sender for sandbox-only test sends before a domain is verified.
    'sandbox_from' => env('SANDBOX_FROM'),

    // The SMTP relay hostname shown on the SMTP credentials page.
    'smtp_host' => env('SMTP_PUBLIC_HOST'),

];
