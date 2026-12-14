<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\DeferredSend;
use App\Models\Domain;
use App\Services\RegionConfig;
use App\Services\RegionThrottle;
use App\Services\SecurityLog;
use App\Services\SendPlane;
use App\Support\SesRegions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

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

    public function update(Request $request, string $region, RegionConfig $config, RegionThrottle $throttle, SendPlane $plane): JsonResponse
    {
        abort_unless(SesRegions::exists($region), 404);

        $data = $request->validate([
            'cost_per_1000_usd' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000'],
            'max_send_rate' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'max_24h_send' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'transactional_reserve_percent' => ['sometimes', 'integer', 'min:0', 'max:90'],
            // true/false = the operator's switch; null = back to SES_REGIONS_ENABLED.
            'accepts_new_domains' => ['sometimes', 'nullable', 'boolean'],
            // How broadcasts reach SES: direct from this server, or the
            // region's SQS + Lambda send plane (only where a cell exists).
            'send_mode' => ['sometimes', \Illuminate\Validation\Rule::in(['direct', 'sqs'])],
        ]);

        if (($data['send_mode'] ?? null) === 'sqs' && ! $plane->configured($region)) {
            return response()->json([
                'message' => 'This region has no send plane cell. Deploy infra/send-plane for it and list it in SENDPLANE_STACKS first.',
                'errors' => ['send_mode' => ['No send plane cell for this region.']],
            ], 422);
        }

        if (array_key_exists('accepts_new_domains', $data) && $data['accepts_new_domains'] === false && $region === SesRegions::default()) {
            return response()->json([
                'message' => 'The default region always takes new domains. Change SES_REGION to move the default first.',
                'errors' => ['accepts_new_domains' => ['The default region always takes new domains.']],
            ], 422);
        }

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

        // The speed limit drives the plane's Lambda pool: resize it now
        // rather than at the next five-minute sendplane:sync.
        $planeSync = null;
        if ($plane->active($region) && array_intersect(array_keys($changes), ['max_send_rate', 'transactional_reserve_percent', 'send_mode'])) {
            try {
                $planeSync = $plane->syncConcurrency($region);
            } catch (\Throwable $e) {
                $planeSync = ['error' => 'Could not resize the sender now; sendplane:sync retries every five minutes.'];
                \Illuminate\Support\Facades\Log::warning('Send plane: concurrency sync after a region change failed', ['region' => $region, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(['data' => $this->present($config, $throttle), 'send_plane_sync' => $planeSync]);
    }

    /**
     * Every domain in $region with its owner, paid ones first: who to contact
     * or move when AWS pauses a region.
     */
    public function domains(string $region): JsonResponse
    {
        abort_unless(SesRegions::exists($region), 404);

        $rows = Domain::where('region', $region)
            ->with('user:id,email,name,plan,is_paused')
            ->get()
            ->map(fn (Domain $d) => [
                'id' => $d->id,
                'domain' => $d->domain,
                'verification_status' => $d->verification_status,
                'sending_enabled' => (bool) $d->sending_enabled,
                'user' => $d->user ? [
                    'id' => $d->user->id,
                    'email' => $d->user->email,
                    'name' => $d->user->name,
                    'plan' => $d->user->plan,
                    'is_paused' => (bool) $d->user->is_paused,
                ] : null,
            ])
            ->sortBy(fn ($r) => [($r['user']['plan'] ?? 'free') === 'free' ? 1 : 0, $r['domain']])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Move every eligible domain in $region to another region in one go
     * (AWS paused $region). dry_run answers what WOULD move. Skips accounts
     * that are suspended, paused or purged (the likely cause of a pause) and
     * inbound-enabled domains (their MX is regional too). One queued job per
     * domain, two seconds apart, so SES identity calls stay under their
     * rate limits; GET .../move-domains reports progress.
     */
    public function moveDomains(Request $request, string $region): JsonResponse
    {
        abort_unless(SesRegions::exists($region), 404);

        $data = $request->validate([
            'to' => ['required', 'string', \Illuminate\Validation\Rule::notIn([$region])],
            'scope' => ['required', \Illuminate\Validation\Rule::in(['paid', 'free', 'all'])],
            'notify' => ['sometimes', 'boolean'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);
        if (! SesRegions::exists($data['to'])) {
            return response()->json(['message' => 'Unknown target region.', 'errors' => ['to' => ['Unknown target region.']]], 422);
        }

        $skipped = ['paused_or_suspended' => 0, 'receiving' => 0, 'free_plan' => 0, 'paid_plan' => 0];
        $ids = [];

        foreach (Domain::where('region', $region)->with('user')->orderBy('id')->get() as $d) {
            $u = $d->user;
            if (! $u || $u->isPurged() || $u->isSuspended() || $u->is_paused) {
                $skipped['paused_or_suspended']++;
            } elseif ($d->inbound_enabled) {
                $skipped['receiving']++;
            } elseif ($data['scope'] === 'paid' && ($u->plan ?? 'free') === 'free') {
                $skipped['free_plan']++;
            } elseif ($data['scope'] === 'free' && ($u->plan ?? 'free') !== 'free') {
                $skipped['paid_plan']++;
            } else {
                $ids[] = $d->id;
            }
        }

        $summary = ['to' => $data['to'], 'count' => count($ids), 'skipped' => $skipped];

        if ($request->boolean('dry_run')) {
            return response()->json(['data' => $summary]);
        }

        $key = \App\Jobs\MoveDomainRegion::progressKey($region);
        Cache::put($key, ['total' => count($ids), 'to' => $data['to'], 'started_at' => now()->toIso8601String()], now()->addDay());

        foreach ($ids as $i => $id) {
            \App\Jobs\MoveDomainRegion::dispatch($id, $region, $data['to'], $request->boolean('notify', true))
                ->delay(now()->addSeconds($i * 2));
        }

        app(SecurityLog::class)->record('admin.region_domains_moved', null, ['from' => $region, 'to' => $data['to'], 'scope' => $data['scope'], 'count' => count($ids)]);

        return response()->json(['data' => $summary + ['progress' => Cache::get($key)]], 202);
    }

    public function moveProgress(string $region): JsonResponse
    {
        abort_unless(SesRegions::exists($region), 404);

        return response()->json(['data' => Cache::get(\App\Jobs\MoveDomainRegion::progressKey($region))]);
    }

    /** @return list<array<string, mixed>> */
    protected function present(RegionConfig $config, RegionThrottle $throttle): array
    {
        $queued = DeferredSend::query()
            ->selectRaw('region, count(*) as messages, coalesce(sum(units), 0) as recipients, min(created_at) as oldest')
            ->groupBy('region')
            ->get()
            ->keyBy('region');

        $plane = app(SendPlane::class);

        return array_map(function (string $region) use ($config, $throttle, $queued, $plane) {
            $row = $config->forRegion($region);
            $q = $queued[$region] ?? null;

            return [
                'id' => $region,
                'label' => SesRegions::label($region),
                'flag' => SesRegions::all()[$region]['flag'] ?? '',
                'enabled' => SesRegions::isEnabled($region),
                'is_default' => $region === SesRegions::default(),
                // The switch: the operator's choice, or null when it follows env.
                'accepts_new_domains' => $row['accepts_new_domains'],
                'enabled_by_env' => SesRegions::enabledByEnv($region),
                'domains' => Domain::where('region', $region)->count(),
                'cost_per_1000_usd' => $row['cost_per_1000_usd'],
                'max_send_rate' => $row['max_send_rate'],
                'max_24h_send' => $row['max_24h_send'],
                'transactional_reserve_percent' => $row['transactional_reserve_percent'],
                'send_mode' => $row['send_mode'],
                'send_plane' => $plane->configured($region) ? ($plane->status($region) ?? []) + ['active' => $plane->active($region)] : null,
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
