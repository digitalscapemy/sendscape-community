<?php

return [

    /*
     * Public signups. Off = only people with a pending team invitation can
     * create an account (a private, self-hosted instance). The operator's
     * own account comes from `php artisan sendscape:install`.
     */
    'signups_enabled' => (bool) env('SIGNUPS_ENABLED', true),
    /*
     * Require 2FA on the operator panel.
     *
     * SHIPS OFF, and must stay off until the operator has actually enrolled.
     * Flipping this in the same deploy that ships 2FA locks the sole operator
     * out of their own panel - the same incident class as the July 4 / 21 / 27
     * IAM gaps. Order: deploy, enroll at /profile, set the env, redeploy.
     * Escape hatch: php artisan user:two-factor:disable <email>
     */
    'require_superadmin_2fa' => env('SECURITY_REQUIRE_SUPERADMIN_2FA', false),

    /*
     * Registration rate limit, per IP (see the `register` limiter in
     * AppServiceProvider). Config rather than literals so the operator can
     * tighten it during an active spam run without a deploy - and so the test
     * suite, which registers in loops, can raise it out of the way.
     */
    'register_rate' => [
        'per_hour' => (int) env('REGISTER_RATE_PER_HOUR', 5),
        'per_day' => (int) env('REGISTER_RATE_PER_DAY', 20),
    ],

    /*
     * Cloudflare Turnstile on the register form.
     *
     * SHIPS INERT: with no secret set the rule passes everything, so dev, the
     * test suite, and a deploy where the env has not been filled in yet all
     * keep registering normally. Set both keys to switch it on - the site key
     * is public (it goes to the browser via /auth/config), the secret is not.
     *
     * A verify call that cannot reach Cloudflare FAILS the registration rather
     * than waving it through: an outage is rare, and the whole point of the
     * check is that it cannot be skipped by breaking it.
     */
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET'),
        'verify_url' => env(
            'TURNSTILE_VERIFY_URL',
            'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        ),
        'timeout' => (int) env('TURNSTILE_TIMEOUT', 5),
    ],

    /*
     * Automatic pause on hard bounces (2026-12-05), over the 24-hour window.
     *
     * `rate` + `min`: AWS's own limit is 5%, so an account over it with 10+
     * hard bounces is paused by us before AWS acts. (Was 50 and 20%/25 until
     * the us-east-1 restriction later the same day: several small senders,
     * each under 50 bounces, took the region to 27.9%.) `severe_rate` + `severe_min`:
     * a list that is mostly dead addresses pauses at the evidence floors.
     * Soft (Transient) bounces never count. Lifted pauses and reviews reset the
     * window, so a fixed account is not re-tripped by its own old bounces.
     */
    'bounce_pause' => [
        'rate' => (float) env('BOUNCE_PAUSE_RATE', 0.05),
        'min' => (int) env('BOUNCE_PAUSE_MIN', 10),
        'severe_rate' => (float) env('BOUNCE_PAUSE_SEVERE_RATE', 0.10),
        'severe_min' => (int) env('BOUNCE_PAUSE_SEVERE_MIN', 20),
    ],

    /*
     * Real client IP behind the edge (App\Http\Middleware\UseEdgeClientIp).
     *
     * Production is Cloudflare -> Traefik -> frontend nginx -> backend, so the
     * X-Forwarded-For chain Laravel sees ends in an internal proxy address and
     * $request->ip() returned the proxy's private address for EVERY visitor - signup_ip, every
     * IP limiter and the SMTP lockout all shared one bucket. The edge header
     * is the one value that names the visitor.
     *
     * Honoured ONLY when the TCP peer is inside `internal_proxies` (the Docker
     * overlay), so a request that reached the container from anywhere else
     * cannot claim an IP. The origin must still accept 80/443 from Cloudflare
     * ranges only, or a client can hit Traefik directly and set the header.
     * Empty header name = off.
     *
     * `edge_secret`: a shared secret the edge adds to every request it
     * forwards (a Cloudflare Transform Rule setting `edge_secret_header`).
     * When set, the edge header is honoured ONLY if the secret matches; a
     * request without it (someone hitting the origin directly) resolves to
     * the internal peer and cannot pick its own IP. Unset = the legacy
     * behaviour (any internal peer is believed) plus a daily warning in the
     * log. Order: add the Transform Rule first, then set the env.
     *
     * Production's overlay is 10.11.0.0/16 (Traefik 10.11.0.x); narrowing
     * CLIENT_IP_INTERNAL_PROXIES to it is recommended. The default stays wide
     * so self-hosted Docker bridges (172.x) keep resolving the visitor.
     */
    'client_ip' => [
        'header' => env('CLIENT_IP_HEADER', 'CF-Connecting-IP'),
        'internal_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'CLIENT_IP_INTERNAL_PROXIES',
            '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,127.0.0.1,::1',
        ))))),
        'edge_secret' => (string) env('CLIENT_IP_EDGE_SECRET', ''),
        'edge_secret_header' => (string) env('CLIENT_IP_EDGE_SECRET_HEADER', 'X-Edge-Secret'),
    ],

    /*
     * Internal SMTP relay (App\Http\Controllers\Internal\SmtpRelayController,
     * used by the separate sendscape-smtp daemon).
     *
     * `/auth` returns a short-lived signed `ticket` (HMAC over the credential,
     * its password hash and an expiry, keyed from APP_KEY) and `/relay`
     * verifies it when sent. `require_ticket` makes it mandatory, so the
     * daemon token plus a (public) SMTP username is no longer enough to send
     * as a customer. Ships OFF: turn it on only after the daemon forwards the
     * ticket (deploy backend, then daemon, then set the env).
     *
     * `ticket_ttl` should exceed the daemon's SMTP session lifetime; the
     * daemon re-authenticates when a relay answers 401 `invalid_ticket`.
     *
     * `daemon_allowed_ips`: optional allow-list (IPs/CIDRs) of the TCP peer
     * that may call the internal API at all. Empty = off.
     */
    'smtp_relay' => [
        'require_ticket' => (bool) env('SMTP_RELAY_REQUIRE_TICKET', false),
        'ticket_ttl' => (int) env('SMTP_RELAY_TICKET_TTL', 1800),
        'daemon_allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'SMTP_DAEMON_ALLOWED_IPS',
            '',
        ))))),
    ],

];
