<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\DeferredSend;
use App\Services\RegionConfig;
use App\Services\RegionThrottle;
use App\Services\SecurityLog;
use App\Support\SesRegions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Superadmin > Regions: per sending region, what 1,000 emails cost us and
 * the SES send rate / 24-hour quota every send is paced to. Limits are
 * entered by hand from the AWS console (SES > Account dashboard, per region);
 * blank = not enforced.
 */
class RegionController extends Controller
{
    public function index(RegionConfig $config, RegionThrottle $throttle): JsonResponse
    {
        return response()->json(['data' => $this->present($config, $throttle)]);
    }

    public function update(Request $request, string $region, RegionConfig $config, RegionThrottle $throttle): JsonResponse
    {
        abort_unless(SesRegions::exists($region), 404);

        $data = $request->validate([
            'cost_per_1000_usd' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000'],
            'max_send_rate' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'max_24h_send' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'transactional_reserve_percent' => ['sometimes', 'integer', 'min:0', 'max:90'],
        ]);

        $before = $config->forRegion($region);
        $config->save($region, $data);
        $after = $config->forRegion($region);

        $changes = [];
        foreach ($data as $key => $_) {
            if ($before[$key] != $after[$key]) {
                $changes[$key] = ['from' => $before[$key], 'to' => $after[$key]];
            }
        }
        if ($changes !== []) {
            app(SecurityLog::class)->record('admin.region_settings_updated', null, ['region' => $region, 'changes' => $changes]);
        }

        return response()->json(['data' => $this->present($config, $throttle)]);
    }

    /** @return list<array<string, mixed>> */
    protected function present(RegionConfig $config, RegionThrottle $throttle): array
    {
        $queued = DeferredSend::query()
            ->selectRaw('region, count(*) as messages, coalesce(sum(units), 0) as recipients, min(created_at) as oldest')
            ->groupBy('region')
            ->get()
            ->keyBy('region');

        return array_map(function (string $region) use ($config, $throttle, $queued) {
            $row = $config->forRegion($region);
            $q = $queued[$region] ?? null;

            return [
                'id' => $region,
                'label' => SesRegions::label($region),
                'flag' => SesRegions::all()[$region]['flag'] ?? '',
                'enabled' => SesRegions::isEnabled($region),
                'is_default' => $region === SesRegions::default(),
                'cost_per_1000_usd' => $row['cost_per_1000_usd'],
                'max_send_rate' => $row['max_send_rate'],
                'max_24h_send' => $row['max_24h_send'],
                'transactional_reserve_percent' => $row['transactional_reserve_percent'],
                'bulk_limits' => $throttle->limitsFor($region, RegionThrottle::BULK),
                // Counted only while a limit is set (no limits = no counters).
                'usage' => [
                    'sent_24h' => $throttle->sentLast24h($region),
                    'this_second' => $throttle->sentThisSecond($region),
                ],
                'queued' => [
                    'messages' => (int) ($q->messages ?? 0),
                    'recipients' => (int) ($q->recipients ?? 0),
                    'oldest_at' => $q?->oldest ? \Illuminate\Support\Carbon::parse($q->oldest)->toIso8601String() : null,
                ],
            ];
        }, $config->regions());
    }
}
