<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        // The default region: every pre-existing domain lives here. Other
        // regions (Malaysia, N. Virginia, ...) are opt-in per domain - see
        // config/ses_regions.php.
        'region' => env('SES_REGION', env('AWS_DEFAULT_REGION', 'ap-southeast-1')),
        // Custom MAIL FROM subdomain base - controls Gmail's "mailed-by" and
        // gives SPF alignment. "send" matches the Resend-style look.
        'mail_from_subdomain' => env('SES_MAIL_FROM_SUBDOMAIN', 'send'),
        // Needed to build identity ARNs for tenant resource associations.
        // Empty = tenant features quietly skip (local dev).
        'account_id' => env('AWS_ACCOUNT_ID'),
        // Configuration set carried on every send once `ses:setup-config-set`
        // has created it and associated it with every tenant: its SNS event
        // destination reports Delivery/Bounce/Complaint/DeliveryDelay/Open/
        // Click for every identity, so feedback no longer depends on
        // per-identity notification topics. Empty = feature off (local dev,
        // tests): sends carry no set and identity topics keep reporting.
        'configuration_set' => env('SES_CONFIGURATION_SET'),

        // Inbound (receiving). SES only receives mail in a few regions, so
        // every domain receives through this ONE region whatever region it
        // sends from. One receipt rule set (catch-all rule) writes the raw
        // MIME to the bucket and notifies SNS_INBOUND_TOPIC_ARN; matching a
        // message to a customer's domain happens in ProcessInboundEmail.
        // `php artisan inbound:provision` sets the AWS side up once.
        'inbound' => [
            'region' => env('SES_INBOUND_REGION', 'us-east-1'),
            'bucket' => env('SES_INBOUND_BUCKET'),
            'prefix' => env('SES_INBOUND_PREFIX', 'raw/'),
            'rule_set' => env('SES_INBOUND_RULE_SET', 'sendscape-inbound'),
        ],
    ],

    'domain_connect' => [
        // Identifiers baked into the service template in
        // github.com/Domain-Connect/Templates ({provider_id}.email.json).
        // Sendscape Cloud's is sendscape.ai. A self-hosted instance needs its
        // own reviewed template before the Auto configure button can work.
        'provider_id' => env('DOMAIN_CONNECT_PROVIDER_ID', 'sendscape.ai'),
        'service_id' => 'email',
        // Regions whose SES DKIM host is regional (not dkim.amazonses.com) need
        // their own registry template, because the base one hardcodes the DKIM
        // host. Region => serviceId (sendscape.ai.<serviceId>.json). A
        // regional-DKIM region missing here gets no Auto configure button.
        'regional_services' => [
            'ap-southeast-5' => 'email-my',
        ],
        // Base64-encoded PEM RSA private key that signs apply URLs; the public
        // half is published as TXT records at {key_id}.{provider_id}. Generate
        // both with `php artisan domain-connect:keys`.
        'private_key' => env('DOMAIN_CONNECT_PRIVATE_KEY'),
        'key_id' => env('DOMAIN_CONNECT_KEY_ID', 'dck1'),
        // Local dev only: pretend every discovered provider supports our
        // template (it 404s everywhere until Cloudflare onboards it).
        'skip_support_check' => env('DOMAIN_CONNECT_SKIP_SUPPORT_CHECK', false),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // GitHub sign-in. Normally set in superadmin > Integrations; these are
    // the fallback (App\Services\GithubAuthConfig).
    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URI'),
    ],

    'sns' => [
        // Verify SNS message signatures in production.
        'verify_signature' => env('SNS_VERIFY_SIGNATURE', true),
        // Only accept events published to our own SES topic. A valid AWS
        // signature only proves *some* AWS account sent it; without this an
        // attacker could subscribe our endpoint to their own topic and publish
        // forged bounce/complaint events. Set this in production.
        'topic_arn' => env('SNS_TOPIC_ARN'),
        // The inbound receipt rule's topic. Accepted by the same endpoint and
        // the same signature check; its notifications become inbound emails.
        'inbound_topic_arn' => env('SNS_INBOUND_TOPIC_ARN'),
    ],

    // Cloudflare R2 - the archive for received mail (App\Services\R2Config).
    // Normally set in superadmin > Integrations; these are the fallback.
    'r2' => [
        'account_id' => env('R2_ACCOUNT_ID'),
        'access_key_id' => env('R2_ACCESS_KEY_ID'),
        'secret_access_key' => env('R2_SECRET_ACCESS_KEY'),
        'bucket' => env('R2_BUCKET'),
    ],

    // Claude, for "Build with AI" in the automation editor. Superadmin >
    // Integrations overrides both.
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL'),
    ],

    'internal' => [
        // Shared secret the Node SMTP daemon uses to call the internal API.
        'smtp_daemon_token' => env('SMTP_DAEMON_TOKEN'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
