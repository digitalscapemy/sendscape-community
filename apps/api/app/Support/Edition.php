<?php

namespace App\Support;

/** Community or Cloud - see config/edition.php. */
final class Edition
{
    public static function name(): string
    {
        return (string) config('edition.name', 'community');
    }

    public static function isCloud(): bool
    {
        return self::name() === 'cloud';
    }

    public static function isCommunity(): bool
    {
        return ! self::isCloud();
    }

    private function __construct() {}
}
