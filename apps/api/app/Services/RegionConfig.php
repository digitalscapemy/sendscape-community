<?php

namespace App\Services;

use App\Models\SesRegionSetting;
use App\Support\SesRegions;
use Illuminate\Support\Facades\Cache;

/**
 * Per-region economics + SES quota (ses_region_settings) and the platform
 * finance settings (USD->MYR rate for legacy MYR rows, payment gateway fees) the profit report
 * uses. Region rows are cached for a minute because RegionThrottle reads
 * them on every send; every write goes through save(), which forgets it.
 */
class RegionConfig
{
    public const CACHE_KEY = 'region-config:v1';

    /**
     * @return array{region: string, cost_per_1000_usd: ?float, max_send_rate: ?int, max_24h_send: ?int, transactional_reserve_percent: int}
     */
    public function forRegion(string $region): array
    {
        $row = $this->rows()[$region] ?? null;

        return [
            'region' => $region,
            'cost_per_1000_usd' => $row['cost_per_1000_usd'] ?? null,
            'max_send_rate' => $row['max_send_rate'] ?? null,
            'max_24h_send' => $row['max_24h_send'] ?? null,
            'transactional_reserve_percent' => (int) ($row['transactional_reserve_percent'] ?? 10),
        ];
    }

    /** USD per 1,000 recipients in $region; 0 when the operator has not set one. */
    public function costPer1000Usd(?string $region): float
    {
        return (float) ($this->forRegion($region ?: SesRegions::default())['cost_per_1000_usd'] ?? 0);
    }

    /** Every known region (registry + any row saved for an unlisted one). @return list<string> */
    public function regions(): array
    {
        return array_values(array_unique(array_merge(
            [SesRegions::default()],
            array_keys(SesRegions::all()),
            array_keys($this->rows()),
        )));
    }

    /** @param  array<string, mixed>  $values */
    public function save(string $region, array $values): SesRegionSetting
    {
        $row = SesRegionSetting::firstOrNew(['region' => $region]);
        $row->fill($values)->save();
        Cache::forget(self::CACHE_KEY);

        return $row;
    }

    /** @return array<string, array<string, mixed>> */
    protected function rows(): array
    {
        return Cache::remember(self::CACHE_KEY, 60, fn () => SesRegionSetting::all()
            ->keyBy('region')
            ->map(fn (SesRegionSetting $r) => $r->only(['cost_per_1000_usd', 'max_send_rate', 'max_24h_send', 'transactional_reserve_percent']))
            ->all());
    }
}
