<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\AccountStats;
use App\Support\SesRegions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Platform-wide Email Metrics: the customer Overview's tiles + chart
 * (AccountStats::sendsFor, same maths) over every account, optionally
 * narrowed to one user and/or one sending domain. Also feeds the two
 * searchable filter pickers.
 */
class EmailMetricsController extends Controller
{
    private const TOP_LIMIT = 5;

    public function index(Request $request, AccountStats $stats): JsonResponse
    {
        $validated = $request->validate([
            ...AccountStats::sendsRules(),
            'user_id' => 'sometimes|integer',
            'region' => ['sometimes', 'string', 'max:32', function ($attr, $value, $fail) {
                if (! SesRegions::exists($value)) {
                    $fail('Unknown region.');
                }
            }],
        ]);

        $userId = isset($validated['user_id']) ? (int) $validated['user_id'] : null;
        $domainId = isset($validated['domain_id']) ? (int) $validated['domain_id'] : null;
        $region = $validated['region'] ?? null;

        // Sandbox test traffic never reached SES - out, like every other stat.
        $base = fn () => SendLog::query()->notSandbox()
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($domainId, fn ($q) => $q->where('domain_id', $domainId))
            ->when($region, fn ($q) => $q->inRegion($region));

        $data = $stats->sendsFor($base, $validated);

        // Who and what is driving the numbers in the same window.
        $from = CarbonImmutable::parse($data['from'])->startOfDay();
        $until = CarbonImmutable::parse($data['to'])->addDay()->startOfDay();
        $inWindow = fn () => $base()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until);

        // Split the total bounce count into hard (what AWS measures, same
        // SendLog::hardBounced scope the rules use) and soft (the rest).
        $sent = (int) $data['totals']['sent'];
        $hard = min((int) $inWindow()->hardBounced()->count(), (int) $data['totals']['bounced']);
        $soft = (int) $data['totals']['bounced'] - $hard;
        $data['totals']['hard_bounced'] = $hard;
        $data['totals']['soft_bounced'] = $soft;
        $data['totals']['hard_bounce_rate'] = $sent ? round($hard / $sent, 4) : 0;
        $data['totals']['soft_bounce_rate'] = $sent ? round($soft / $sent, 4) : 0;

        $data['top_users'] = $this->top($inWindow(), 'user_id', fn (array $ids) => User::whereIn('id', $ids)
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(fn ($u) => [$u->id => ['name' => $u->name, 'email' => $u->email]]));

        $data['top_domains'] = $this->top($inWindow(), 'domain_id', fn (array $ids) => Domain::withTrashed()
            ->whereIn('id', $ids)
            ->get(['id', 'domain', 'user_id'])
            ->mapWithKeys(fn ($d) => [$d->id => ['domain' => $d->domain, 'user_id' => $d->user_id]]));

        $data['regions'] = $this->regionOptions();
        $data['by_region'] = $this->byRegion($inWindow, $data['regions']);

        return response()->json(['data' => $data]);
    }

    /**
     * Real sends per region in the window, with the reputation rates, so the
     * whole platform reads at a glance. One count per region through the
     * same inRegion scope the filter uses, so a row here and the filtered
     * page can never disagree. Regions with no sends are left out.
     */
    private function byRegion(\Closure $inWindow, array $regions): array
    {
        $out = [];
        foreach ($regions as $region) {
            $r = $inWindow()
                ->inRegion($region['id'])
                ->whereIn('status', SendLog::SENT_STATUSES)
                ->selectRaw('count(*) as sent')
                ->selectRaw("sum(case when status = 'bounced' then 1 else 0 end) as bounced")
                ->selectRaw("sum(case when status = 'complained' then 1 else 0 end) as complained")
                ->toBase()
                ->first();

            $sent = (int) ($r->sent ?? 0);
            if ($sent === 0) {
                continue;
            }

            $out[] = [
                ...$region,
                'sent' => $sent,
                'bounce_rate' => round(((int) $r->bounced) / $sent, 4),
                'complaint_rate' => round(((int) $r->complained) / $sent, 4),
            ];
        }
        usort($out, fn ($a, $b) => $b['sent'] <=> $a['sent']);

        return $out;
    }

    /** Picker options: enabled regions plus any region a domain still lives in. */
    private function regionOptions(): array
    {
        $ids = array_unique(array_merge(
            SesRegions::enabled(),
            Domain::withTrashed()->distinct()->pluck('region')->filter()->all(),
        ));
        $ids = array_values(array_filter($ids, fn ($id) => SesRegions::exists($id)));
        sort($ids);

        return array_map(fn ($id) => [
            'id' => $id,
            'label' => SesRegions::label($id),
            'flag' => SesRegions::all()[$id]['flag'] ?? '',
        ], $ids);
    }

    /** User picker: name/email search, newest first. */
    public function users(Request $request): JsonResponse
    {
        $search = trim((string) $request->string('search'));

        $users = User::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($qq) => $qq
                ->where('email', 'like', "%{$search}%")
                ->orWhere('name', 'like', "%{$search}%")))
            ->latest('id')
            ->limit(20)
            ->get(['id', 'name', 'email']);

        return response()->json(['data' => $users]);
    }

    /** Domain picker: every account's sending domains, optionally one user's. */
    public function domains(Request $request): JsonResponse
    {
        $search = trim((string) $request->string('search'));

        $domains = Domain::query()
            ->with('user:id,email')
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($search !== '', fn ($q) => $q->where('domain', 'like', "%{$search}%"))
            ->orderBy('domain')
            ->limit(20)
            ->get(['id', 'domain', 'user_id']);

        return response()->json(['data' => $domains->map(fn ($d) => [
            'id' => $d->id,
            'domain' => $d->domain,
            'user_id' => $d->user_id,
            'user_email' => $d->user?->email,
        ])]);
    }

    /**
     * Top rows by real sends (SENT_STATUSES - refusals never reached SES)
     * grouped on $column, with bounce/complaint counts for the rates.
     */
    private function top($query, string $column, \Closure $labels): array
    {
        $rows = $query
            ->whereNotNull($column)
            ->whereIn('status', SendLog::SENT_STATUSES)
            ->selectRaw("{$column} as id, count(*) as sent")
            ->selectRaw("sum(case when status = 'bounced' then 1 else 0 end) as bounced")
            ->selectRaw("sum(case when status = 'complained' then 1 else 0 end) as complained")
            ->groupBy($column)
            ->orderByDesc('sent')
            ->limit(self::TOP_LIMIT)
            ->get();

        $meta = $labels($rows->pluck('id')->all());

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            ...($meta[$r->id] ?? []),
            'sent' => (int) $r->sent,
            'bounce_rate' => $r->sent ? round($r->bounced / $r->sent, 4) : 0,
            'complaint_rate' => $r->sent ? round($r->complained / $r->sent, 4) : 0,
        ])->all();
    }
}
