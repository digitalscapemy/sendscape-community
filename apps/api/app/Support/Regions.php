<?php

namespace App\Support;

use DateTimeZone;

/**
 * World regions for voucher targeting, derived from PHP's tzdata so there is
 * no country list to maintain: a country's region is the continent of its
 * first timezone (Asia/..., Europe/...), with America split into North and
 * South, and two hand-made groups on top that the continents do not express -
 * Southeast Asia (Malaysia-first) and the Middle East (tzdata files it under
 * Asia). A country can be in more than one region (MY is asia AND
 * southeast_asia).
 */
class Regions
{
    public const LABELS = [
        'asia' => 'Asia',
        'southeast_asia' => 'Southeast Asia',
        'middle_east' => 'Middle East',
        'europe' => 'Europe',
        'africa' => 'Africa',
        'north_america' => 'North & Central America',
        'south_america' => 'South America',
        'oceania' => 'Oceania',
    ];

    protected const SOUTHEAST_ASIA = ['BN', 'KH', 'ID', 'LA', 'MY', 'MM', 'PH', 'SG', 'TH', 'VN', 'TL'];

    protected const MIDDLE_EAST = ['AE', 'BH', 'CY', 'EG', 'IQ', 'IR', 'IL', 'JO', 'KW', 'LB', 'OM', 'PS', 'QA', 'SA', 'SY', 'TR', 'YE'];

    protected const SOUTH_AMERICA = ['AR', 'BO', 'BR', 'CL', 'CO', 'EC', 'FK', 'GF', 'GY', 'PY', 'PE', 'SR', 'UY', 'VE'];

    /** @return list<string> region keys $country belongs to */
    public static function of(?string $country): array
    {
        $country = strtoupper((string) $country);

        if (! preg_match('/^[A-Z]{2}$/', $country)) {
            return [];
        }

        $regions = [];

        try {
            $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country);
        } catch (\Throwable) {
            $zones = [];
        }

        // The continent most of the country's zones sit on - not simply the
        // first (AU lists Antarctica/Macquarie first). Antarctic research
        // stations never decide a country's region.
        $counts = array_count_values(array_filter(
            array_map(fn ($z) => strstr($z, '/', true) ?: null, $zones),
            fn ($c) => $c !== null && $c !== 'Antarctica',
        ));
        arsort($counts);
        $continent = array_key_first($counts);

        $regions[] = match ($continent) {
            'Asia' => 'asia',
            'Europe' => 'europe',
            'Africa' => 'africa',
            'Australia', 'Pacific' => 'oceania',
            'America' => in_array($country, self::SOUTH_AMERICA, true) ? 'south_america' : 'north_america',
            default => null,
        };

        if (in_array($country, self::SOUTHEAST_ASIA, true)) {
            $regions[] = 'southeast_asia';
        }

        if (in_array($country, self::MIDDLE_EAST, true)) {
            $regions[] = 'middle_east';
        }

        return array_values(array_unique(array_filter($regions)));
    }

    /** @return list<array{key: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn ($k) => ['key' => $k, 'label' => self::LABELS[$k]], array_keys(self::LABELS));
    }

    /** @return list<string> every ISO country code tzdata knows */
    public static function countries(): array
    {
        $codes = array_keys(Timezones::byCountry());
        sort($codes);

        return $codes;
    }
}
