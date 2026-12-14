<?php

namespace App\Http\Controllers;

use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

/**
 * Dynamic Client Registration (POST /oauth/register) with stricter redirect
 * URI checks than laravel/mcp's. Anyone can register a client, so the
 * redirect URI is the only thing deciding where an authorization code goes.
 *
 * On top of the vendor rules (https only on config('mcp.redirect_domains'),
 * custom schemes only from config('mcp.custom_schemes')):
 *  - plain http only to a loopback host (localhost, 127.0.0.1, [::1]), any port;
 *  - no userinfo: the vendor's prefix check let "http://localhost:x@evil.com/"
 *    through, whose real host is evil.com;
 *  - no fragment (RFC 6749 3.1.2), no whitespace, control chars or backslashes.
 * javascript:, data:, file: etc. are refused because they are not allow-listed.
 *
 * Bound over the vendor controller in McpServiceProvider. Only affects new
 * registrations: existing clients keep the redirect URIs they registered.
 */
class McpClientRegistrationController extends OAuthRegisterController
{
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    protected function isValidRedirectUri(string $value): bool
    {
        if (! parent::isValidRedirectUri($value)) {
            return false;
        }

        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $value)) {
            return false;
        }

        $parts = parse_url($value);

        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return match ($parts['scheme'] ?? '') {
            'http' => in_array($host, self::LOOPBACK_HOSTS, true),
            // Domain allow-list is applied after this by the vendor rule.
            'https' => $host !== '',
            // An allow-listed native app scheme (parent checked it).
            default => true,
        };
    }
}
