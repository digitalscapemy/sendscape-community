<?php

namespace App\Support;

use DateTimeZone;
use Illuminate\Support\Carbon;

/**
 * The timezone list, served from the server rather than read from the browser.
 *
 * Browser ICU tzdata and PHP tzdata disagree by a handful of identifiers per
 * release. If the <select> were populated from Intl.supportedValuesOf() the
 * mismatch would surface as an unexplainable 422 on a value the form itself
 * offered. Sourcing both the options and the validation rule from
 * DateTimeZone::listIdentifiers() makes that impossible.
 */
class Timezones
{
    /** @return list<string> */
    public static function all(): array
    {
        // Memoized per request: this builds ~420 strings and the validation
        // rule asks for it on every preferences write.
        static $ids = null;

        return $ids ??= DateTimeZone::listIdentifiers();
    }

    /** The ISO country a zone belongs to, or null (UTC and friends). */
    public static function countryOf(string $zone): ?string
    {
        try {
            $cc = (new DateTimeZone($zone))->getLocation()['country_code'] ?? null;
        } catch (\Throwable) {
            return null;
        }

        return is_string($cc) && preg_match('/^[A-Z]{2}$/', $cc) ? $cc : null;
    }

    /**
     * Every country with its zones (picker rows), for the "country first,
     * timezone follows" quota popup. `default` is the zone a single click
     * should land on: the country's main zone (AccountTime::forCountry).
     *
     * @return array<string, array{zones: list<array{id: string, label: string, offset: string, group: string}>, default: string}>
     */
    public static function byCountry(): array
    {
        static $map = null;

        if ($map !== null) {
            return $map;
        }

        $map = [];
        foreach (static::options() as $row) {
            if ($cc = static::countryOf($row['id'])) {
                $map[$cc]['zones'][] = $row;
            }
        }

        foreach ($map as $cc => &$entry) {
            $ids = array_column($entry['zones'], 'id');
            $primary = AccountTime::forCountry($cc);
            $entry['default'] = in_array($primary, $ids, true) ? $primary : $ids[0];
        }
        unset($entry);
        ksort($map);

        return $map;
    }

    /** Is `$zone` one of `$country`'s zones? */
    public static function inCountry(string $zone, string $country): bool
    {
        return in_array($zone, array_column(static::byCountry()[$country]['zones'] ?? [], 'id'), true);
    }

    /**
     * Grouped and offset-labelled for the picker.
     *
     * @return list<array{id: string, label: string, offset: string, group: string}>
     */
    public static function options(): array
    {
        $now = Carbon::now('UTC');

        return array_map(function (string $id) use ($now) {
            $offset = $now->copy()->setTimezone($id)->format('P');
            $parts = explode('/', $id, 2);

            return [
                'id' => $id,
                // "Asia/Kuala_Lumpur" reads better as "Kuala Lumpur".
                'label' => str_replace('_', ' ', $parts[1] ?? $id),
                'offset' => $offset,
                'group' => $parts[0],
            ];
        }, static::all());
    }
}
