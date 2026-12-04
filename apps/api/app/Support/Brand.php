<?php

namespace App\Support;

/**
 * The instance's public identity (config/brand.php), with every unset value
 * derived from FRONTEND_URL's host. Read through here rather than hardcoding
 * a hostname, so a self-hosted install and Sendscape Cloud both say the
 * right thing.
 */
final class Brand
{
    public static function name(): string
    {
        return (string) self::cfg('brand.name', 'Sendscape');
    }

    /** The public site / dashboard host, e.g. "sendscape.ai". */
    public static function host(): string
    {
        $host = parse_url((string) self::cfg('app.frontend_url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : 'localhost';
    }

    public static function siteUrl(): string
    {
        return rtrim((string) self::cfg('app.frontend_url'), '/');
    }

    public static function apiUrl(): string
    {
        return rtrim((string) self::cfg('app.url'), '/');
    }

    public static function supportEmail(): string
    {
        return (string) (self::cfg('brand.support_email') ?: 'support@'.self::host());
    }

    public static function sandboxDomain(): string
    {
        return strtolower((string) (self::cfg('brand.sandbox_domain') ?: 'sandbox.'.self::host()));
    }

    public static function sandboxFrom(): string
    {
        return (string) (self::cfg('brand.sandbox_from') ?: 'onboarding@'.self::host());
    }

    public static function smtpHost(): string
    {
        return (string) (self::cfg('brand.smtp_host') ?: 'smtp.'.self::host());
    }

    /** "Contact support@... ." - the tail most refusals end with. */
    public static function contact(): string
    {
        return 'Contact '.self::supportEmail().'.';
    }

    /** Config when the app is booted; the default otherwise (plain unit tests, early boot). */
    private static function cfg(string $key, mixed $default = null): mixed
    {
        return function_exists('app') && app()->bound('config') ? config($key, $default) : $default;
    }
}
