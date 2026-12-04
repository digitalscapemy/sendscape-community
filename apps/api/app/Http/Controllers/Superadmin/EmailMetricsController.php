<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\AccountStats;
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
        ]);

        $userId = isset($validated['user_id']) ? (int) $validated['user_id'] : null;
        $domainId = isset($validated['domain_id']) ? (int) $validated['domain_id'] : null;

        // Sandbox test traffic never reached SES - out, like every other stat.
        $base = fn () => SendLog::query()->notSandbox()
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($domainId, fn ($q) => $q->where('domain_id', $domainId));

        $data = $stats->sendsFor($base, $validated);

        // Who and what is driving the numbers in the same window.
        $from = CarbonImmutable::parse($data['from'])->startOfDay();
        $until = CarbonImmutable::parse($data['to'])->addDay()->startOfDay();
        $inWindow = fn () => $base()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until);

        $data['top_users'] = $this->top($inWindow(), 'user_id', fn (array $ids) => User::whereIn('id', $ids)
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(fn ($u) => [$u->id => ['name' => $u->name, 'email' => $u->email]]));

        $data['top_domains'] = $this->top($inWindow(), 'domain_id', fn (array $ids) => Domain::withTrashed()
            ->whereIn('id', $ids)
            ->get(['id', 'domain', 'user_id'])
            ->mapWithKeys(fn ($d) => [$d->id => ['domain' => $d->domain, 'user_id' => $d->user_id]]));

        return response()->json(['data' => $data]);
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
