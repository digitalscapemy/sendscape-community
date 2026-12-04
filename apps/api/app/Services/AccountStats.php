<?php

namespace App\Services;

use App\Contracts\QuotaPolicy;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Account health numbers, shared by the dashboard (OverviewController,
 * StatsController) and the MCP get_account_overview / get_send_stats tools.
 */
class AccountStats
{
    // Refusals (failed + rejected) are charted as one `failed` series but stay
    // OUT of `sent` and every rate - same rule as SendLog::sent().
    private const FAILED_STATUSES = ['failed', 'rejected'];

    // Longest window we will zero-fill. Retention is 30/90 days, so real
    // ranges are far below this; it only stops a crafted from/to building a
    // decades-long array.
    private const MAX_DAYS = 366;

    /** The health cockpit feed: quota usage + reputation gauges for the Overview. */
    public function overview(User $user): array
    {
        $dayCount = QuotaCounter::currentDayCount($user);
        $monthCount = QuotaCounter::currentMonthCount($user);

        // Sandbox rows never reached SES - out of the gauges, but kept in
        // "recent" below, where seeing your quickstart test is the point.
        $total = $user->sendLogs()->notSandbox()->sent()->count();
        $bounced = $user->sendLogs()->notSandbox()->hardBounced()->count();
        $complained = $user->sendLogs()->notSandbox()->where('status', 'complained')->count();

        $recent = $user->sendLogs()->latest()->limit(8)->get(['id', 'to_address', 'subject', 'status', 'created_at']);

        return [
            'quota' => [
                // Effective limits: the account's own, or a boost on top
                // (a promo voucher in Cloud) when higher - what SendCore enforces.
                'day' => ['used' => $dayCount, 'limit' => $user->effectiveDailyLimit()],
                'month' => [
                    'used' => $monthCount,
                    'limit' => $user->effectiveMonthlyLimit(),
                    'resets_on' => QuotaCounter::monthResetsOn($user)->toDateString(),
                ],
            ],
            'voucher' => app(QuotaPolicy::class)->presentBoost($user),
            'reputation' => [
                'total' => $total,
                'bounce_rate' => $total ? round($bounced / $total, 4) : 0,
                'complaint_rate' => $total ? round($complained / $total, 4) : 0,
                // The AWS limits drawn on the gauge.
                // The published limits (crossing one opens a review).
                'bounce_limit' => SuppressionService::BOUNCE_RATE_LIMIT,
                'complaint_limit' => SuppressionService::COMPLAINT_RATE_LIMIT,
            ],
            'account' => [
                'is_paused' => $user->is_paused,
                'paused_reason' => $user->paused_reason,
            ],
            // Status, score and the one line that matters, plus where to
            // read the full report (Health page / GET /api/health).
            'health' => app(AccountHealth::class)->summaryFor($user),
            'recent_sends' => $recent,
        ];
    }

    /** @return array<string, string> */
    public static function sendsRules(): array
    {
        return [
            // `all` = from the first real send in scope (Email Metrics' "All time").
            'range' => 'sometimes|in:7,14,30,all',
            'domain_id' => 'sometimes|integer',
            'from' => 'sometimes|date_format:Y-m-d',
            'to' => 'sometimes|date_format:Y-m-d',
        ];
    }

    /**
     * Per-day send counts by status plus period totals and previous-period
     * totals for the delta badges.
     *
     * @param  array<string, mixed>  $validated  checked against sendsRules()
     */
    public function sends(User $user, array $validated): array
    {
        $domainId = isset($validated['domain_id']) ? (int) $validated['domain_id'] : null;

        // Sandbox test traffic never reached SES; it is not a send. The builder
        // is scoped to the caller, so a foreign domain_id just matches nothing.
        return $this->sendsFor(fn () => $user->sendLogs()->notSandbox()
            ->when($domainId, fn ($q) => $q->where('domain_id', $domainId)), $validated);
    }

    /**
     * The sends() maths over any send_logs scope. $base must return a fresh
     * builder on every call (it is queried several times); the superadmin
     * Email Metrics page passes a platform-wide one.
     *
     * @param  Closure(): Builder|HasMany  $base
     * @param  array<string, mixed>  $validated  checked against sendsRules()
     */
    public function sendsFor(Closure $base, array $validated): array
    {
        // App timezone is Asia/Kuala_Lumpur and created_at is stored as a
        // naive MYT string, so date(created_at) already yields the correct
        // local calendar day on both SQLite and Postgres.
        $today = CarbonImmutable::now()->startOfDay();
        $end = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->startOfDay() : $today;
        $range = null;

        if (isset($validated['from'])) {
            $start = CarbonImmutable::parse($validated['from'])->startOfDay();
        } elseif (isset($validated['to']) || ($validated['range'] ?? null) === 'all') {
            // Open start: from the first real send in scope.
            $start = $this->firstDay($base(), $end);
        } else {
            $range = (int) ($validated['range'] ?? 7);
            $start = $today->subDays($range - 1);
        }
        $bounded = $range !== null || isset($validated['from']);

        if ($start->gt($end)) {
            $start = $end;
        }
        if ($start->diffInDays($end) >= self::MAX_DAYS) {
            $start = $end->subDays(self::MAX_DAYS - 1);
        }
        $until = $end->addDay();

        $rows = $base()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $until)
            ->selectRaw('date(created_at) as day, status, count(*) as c')
            ->groupBy(DB::raw('date(created_at)'), 'status')
            ->get();

        $keys = [...SendLog::SENT_STATUSES, 'failed'];
        $days = [];
        foreach (CarbonPeriod::create($start, $end) as $date) {
            $days[] = $date->toDateString();
        }
        $series = array_fill_keys($keys, array_fill(0, count($days), 0));
        $index = array_flip($days);
        foreach ($rows as $row) {
            $key = in_array($row->status, self::FAILED_STATUSES, true) ? 'failed' : $row->status;
            if (isset($index[$row->day], $series[$key])) {
                $series[$key][$index[$row->day]] += (int) $row->c;
            }
        }

        $totals = array_map('array_sum', $series);
        $sent = array_sum(array_intersect_key($totals, array_flip(SendLog::SENT_STATUSES)));

        return [
            'range' => $range,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'days' => $days,
            'series' => $series,
            'totals' => [
                'sent' => $sent,
                'accepted' => $totals['accepted'],
                'delayed' => $totals['delayed'],
                'delivered' => $totals['delivered'],
                'bounced' => $totals['bounced'],
                'complained' => $totals['complained'],
                'failed' => $totals['failed'],
                'delivery_rate' => $sent ? round($totals['delivered'] / $sent, 4) : 0,
                'bounce_rate' => $sent ? round($totals['bounced'] / $sent, 4) : 0,
                'complaint_rate' => $sent ? round($totals['complained'] / $sent, 4) : 0,
            ],
            // All time has no "before" to compare against.
            'previous' => $bounded ? $this->previous($base(), $start, $until) : null,
        ];
    }

    /** First day with a real send in scope, or $fallback when there are none. */
    private function firstDay($query, CarbonImmutable $fallback): CarbonImmutable
    {
        $first = $query->min('created_at');

        return $first ? CarbonImmutable::parse($first)->startOfDay() : $fallback;
    }

    /** Totals for the same-length window immediately before [$start, $until). */
    private function previous($query, CarbonImmutable $start, CarbonImmutable $until): array
    {
        $prevStart = $start->subDays((int) $start->diffInDays($until));

        $counts = $query
            ->where('created_at', '>=', $prevStart)
            ->where('created_at', '<', $start)
            ->whereIn('status', SendLog::SENT_STATUSES)
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        return [
            'sent' => (int) $counts->sum(),
            'delivered' => (int) ($counts['delivered'] ?? 0),
            'bounced' => (int) ($counts['bounced'] ?? 0),
            'complained' => (int) ($counts['complained'] ?? 0),
        ];
    }
}
