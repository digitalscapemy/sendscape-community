<?php

namespace App\Support;

/**
 * The SES region registry (config/ses_regions.php): which regions exist,
 * which take new domains, where each one's feedback topic lives, and which
 * one is closest to a customer.
 */
class SesRegions
{
    protected const MALAYSIA = ['MY', 'BN'];

    protected const NORTH_ASIA = ['JP', 'KR', 'KP', 'TW', 'HK', 'MO', 'CN', 'MN'];

    protected const SOUTH_AMERICA = ['AR', 'BO', 'BR', 'CL', 'CO', 'EC', 'FK', 'GF', 'GY', 'PE', 'PY', 'SR', 'UY', 'VE'];

    protected const NORTH_AMERICA = [
        'US', 'CA', 'MX', 'GL', 'BM', 'PM',
        // Central America + the Caribbean are closer to Virginia than to Sao Paulo.
        'BZ', 'CR', 'SV', 'GT', 'HN', 'NI', 'PA',
        'AG', 'AI', 'AW', 'BB', 'BL', 'BQ', 'BS', 'CU', 'CW', 'DM', 'DO', 'GD', 'GP', 'HT', 'JM', 'KN', 'KY',
        'LC', 'MF', 'MQ', 'MS', 'PR', 'SX', 'TC', 'TT', 'VC', 'VG', 'VI',
    ];

    /** Europe, Africa and the Middle East: Ireland. */
    protected const EMEA = [
        'AD', 'AL', 'AT', 'AX', 'BA', 'BE', 'BG', 'BY', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FO',
        'FR', 'GB', 'GG', 'GI', 'GR', 'HR', 'HU', 'IE', 'IM', 'IS', 'IT', 'JE', 'LI', 'LT', 'LU', 'LV', 'MC',
        'MD', 'ME', 'MK', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'RS', 'RU', 'SE', 'SI', 'SJ', 'SK', 'SM', 'UA',
        'VA', 'XK',
        'AE', 'AM', 'AZ', 'BH', 'GE', 'IL', 'IQ', 'IR', 'JO', 'KW', 'LB', 'OM', 'PS', 'QA', 'SA', 'SY', 'TR', 'YE',
        'AO', 'BF', 'BI', 'BJ', 'BW', 'CD', 'CF', 'CG', 'CI', 'CM', 'CV', 'DJ', 'DZ', 'EG', 'EH', 'ER', 'ET',
        'GA', 'GH', 'GM', 'GN', 'GQ', 'GW', 'KE', 'KM', 'LR', 'LS', 'LY', 'MA', 'MG', 'ML', 'MR', 'MU', 'MW',
        'MZ', 'NA', 'NE', 'NG', 'RE', 'RW', 'SC', 'SD', 'SH', 'SL', 'SN', 'SO', 'SS', 'ST', 'SZ', 'TD', 'TG',
        'TN', 'TZ', 'UG', 'YT', 'ZA', 'ZM', 'ZW',
    ];

    /** When the closest region is not enabled yet, the next-best ones to try. */
    protected const FALLBACK = [
        'ap-southeast-5' => ['ap-southeast-1', 'ap-northeast-1'],
        'ap-northeast-1' => ['ap-southeast-1', 'us-east-1'],
        'ap-southeast-1' => ['ap-northeast-1', 'eu-west-1'],
        'us-east-1' => ['eu-west-1', 'sa-east-1'],
        'sa-east-1' => ['us-east-1', 'eu-west-1'],
        'eu-west-1' => ['us-east-1', 'ap-southeast-1'],
    ];

    /** The region every pre-existing domain lives in (SES_REGION). Always enabled. */
    public static function default(): string
    {
        return (string) config('services.ses.region');
    }

    /** @return array<string, array{label: string, flag: string, sns_topic_arn: ?string}> */
    public static function all(): array
    {
        return config('ses_regions.regions', []);
    }

    public static function exists(?string $region): bool
    {
        return $region !== null && (isset(self::all()[$region]) || $region === self::default());
    }

    /**
     * Regions that accept new domains, default first: SES_REGIONS_ENABLED,
     * then the Superadmin > Regions switches on top (they win). The default
     * region always stays on - it is where a domain goes when nothing else is.
     *
     * @return array<int, string>
     */
    public static function enabled(): array
    {
        $enabled = (array) config('ses_regions.enabled', []);

        foreach (app(\App\Services\RegionConfig::class)->newDomainOverrides() as $region => $on) {
            $enabled = $on
                ? array_merge($enabled, [$region])
                : array_values(array_diff($enabled, [$region]));
        }

        $enabled = array_values(array_unique(array_merge([self::default()], $enabled)));

        return array_values(array_filter($enabled, fn (string $r) => self::exists($r)));
    }

    /** Whether SES_REGIONS_ENABLED alone (no operator switch) offers $region. */
    public static function enabledByEnv(string $region): bool
    {
        return $region === self::default() || in_array($region, (array) config('ses_regions.enabled', []), true);
    }

    public static function isEnabled(?string $region): bool
    {
        return $region !== null && in_array($region, self::enabled(), true);
    }

    public static function label(string $region): string
    {
        return self::all()[$region]['label'] ?? $region;
    }

    /**
     * The SNS topic this region's SES publishes feedback to. The default
     * region keeps reading SNS_TOPIC_ARN, so a single-region install needs no
     * new setting.
     */
    public static function topicArn(string $region): ?string
    {
        $own = self::all()[$region]['sns_topic_arn'] ?? null;

        if ($region === self::default()) {
            return config('services.sns.topic_arn') ?: $own;
        }

        return $own ?: null;
    }

    /** Where SES publishes this region's Easy DKIM keys (the CNAME target host). */
    public static function dkimDomain(?string $region): string
    {
        return self::all()[$region ?: self::default()]['dkim_domain'] ?? self::DEFAULT_DKIM_DOMAIN;
    }

    public const DEFAULT_DKIM_DOMAIN = 'dkim.amazonses.com';

    /** @return array<int, string> Every configured feedback topic - what SnsController accepts. */
    public static function topicArns(): array
    {
        $regions = array_unique(array_merge([self::default()], array_keys(self::all())));

        return array_values(array_unique(array_filter(array_map(fn (string $r) => self::topicArn($r), $regions))));
    }

    /** The closest ENABLED region to a customer in $country, else the default. */
    public static function recommendedFor(?string $country): string
    {
        $closest = self::closest(strtoupper((string) $country));

        foreach (array_merge([$closest], self::FALLBACK[$closest] ?? []) as $region) {
            if (self::isEnabled($region)) {
                return $region;
            }
        }

        return self::default();
    }

    protected static function closest(string $country): string
    {
        return match (true) {
            in_array($country, self::MALAYSIA, true) => 'ap-southeast-5',
            in_array($country, self::NORTH_ASIA, true) => 'ap-northeast-1',
            in_array($country, self::SOUTH_AMERICA, true) => 'sa-east-1',
            in_array($country, self::NORTH_AMERICA, true) => 'us-east-1',
            in_array($country, self::EMEA, true) => 'eu-west-1',
            default => 'ap-southeast-1',
        };
    }

    /**
     * The picker's list, in display order.
     *
     * @return array<int, array{id: string, label: string, flag: string, enabled: bool}>
     */
    public static function present(): array
    {
        return array_values(array_map(fn (string $id) => [
            'id' => $id,
            'label' => self::label($id),
            'flag' => self::all()[$id]['flag'] ?? '',
            'enabled' => self::isEnabled($id),
        ], array_keys(self::all())));
    }
}
