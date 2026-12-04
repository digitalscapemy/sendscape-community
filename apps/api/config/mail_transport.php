<?php

/*
|--------------------------------------------------------------------------
| Mail transport (where customer email leaves from)
|--------------------------------------------------------------------------
|
| "ses"  - Amazon SES (what Sendscape Cloud runs). Full feature set: tenants,
|          configuration sets, tracking domains, delivery events over SNS,
|          receiving. Configured in config/services.php (ses) and
|          config/ses_regions.php.
| "smtp" - any SMTP relay: your own Postfix, or a provider's SMTP endpoint.
|          Sendscape signs every message with the domain's own DKIM key and
|          shows the TXT record to publish. Delivery events, receiving and
|          tracking domains are not available on this driver.
|
| This is platform mail-flow only. Sendscape's own notification mail (password
| resets, alerts) still goes through Laravel's MAIL_MAILER.
*/

return [
    'driver' => env('SENDSCAPE_MAIL_DRIVER', 'ses'),

    'smtp' => [
        'host' => env('SENDSCAPE_SMTP_HOST', '127.0.0.1'),
        'port' => (int) env('SENDSCAPE_SMTP_PORT', 587),
        'username' => env('SENDSCAPE_SMTP_USERNAME'),
        'password' => env('SENDSCAPE_SMTP_PASSWORD'),
        // "tls" (STARTTLS when offered, the default), "ssl" (implicit TLS,
        // usually port 465) or "none" (plain - only for a relay on localhost).
        'encryption' => env('SENDSCAPE_SMTP_ENCRYPTION', 'tls'),
        'timeout' => (int) env('SENDSCAPE_SMTP_TIMEOUT', 30),

        // DKIM: Sendscape generates a key per domain and signs every message.
        // Set false when the relay signs with its own key instead.
        'dkim_sign' => (bool) env('SENDSCAPE_SMTP_DKIM_SIGN', true),
        'dkim_selector' => env('SENDSCAPE_SMTP_DKIM_SELECTOR', 'sendscape'),
        'dkim_bits' => (int) env('SENDSCAPE_SMTP_DKIM_BITS', 2048),

        // What the relay needs in the customer's SPF record, e.g.
        // "include:spf.example.net" or "ip4:203.0.113.10". Empty = no SPF
        // record is suggested.
        'spf' => env('SENDSCAPE_SMTP_SPF'),

        // Envelope sender (Return-Path). Empty = the message's From address.
        'return_path' => env('SENDSCAPE_SMTP_RETURN_PATH'),
    ],
];
