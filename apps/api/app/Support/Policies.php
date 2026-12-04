<?php

namespace App\Support;

use InvalidArgumentException;

/** Reads config/policies.php. */
class Policies
{
    /** @return array<string, array{name: string, version: string, path: string}> */
    public static function all(): array
    {
        return (array) config('policies.policies', []);
    }

    public static function exists(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /** @return array{name: string, version: string, path: string, key: string, url: string} */
    public static function get(string $key): array
    {
        $p = self::all()[$key] ?? throw new InvalidArgumentException("Unknown policy [{$key}].");

        return $p + ['key' => $key, 'url' => DashboardUrl::public($p['path'])];
    }

    public static function version(string $key): string
    {
        return self::get($key)['version'];
    }

    /** @return list<string> */
    public static function requiredFor(string $context): array
    {
        return array_values((array) config("policies.required.{$context}", []));
    }

    /** Public listing for the frontend and the superadmin page. */
    public static function present(): array
    {
        return array_values(array_map(fn ($key) => self::get($key), array_keys(self::all())));
    }
}
