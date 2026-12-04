<?php

namespace App\Support;

/**
 * Links for platform email.
 *
 * The dashboard lives at /user/*; the acting account is chosen in the SPA,
 * never in the URL, so these links work for whoever opens them.
 */
class DashboardUrl
{
    public static function to(string $path = ''): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');
        $path = $path === '' ? '' : '/'.ltrim($path, '/');

        return $base.'/user'.$path;
    }

    /** A public page outside the dashboard, e.g. the unsubscribe surface. */
    public static function public(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/'.ltrim($path, '/');
    }
}
