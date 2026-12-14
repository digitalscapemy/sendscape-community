<?php

namespace App\Services;

use App\Models\AccountRestriction;
use App\Models\Appeal;
use App\Models\QuotaCounter;
use App\Models\SecurityEvent;
use App\Models\SendLog;
use App\Models\User;
use App\Support\DashboardUrl;
use App\Support\SendingThresholds;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Everything that decides whether an account gets paused, in one report:
 * the same counts and the same thresholds SuppressionService enforces, plus
 * how much room is left before the next automatic pause.
 *
 * Read-only. Feeds the customer Health page, the overview summary, the MCP
 * overview tool, the snapshot stored on a restriction or appeal, and the
 * operator's appeal review.
 */
class AccountHealth
{
    public const HEALTHY = 'healthy';

    public const WARNING = 'warning';

    public const AT_RISK = 'at_risk';

    public const REVIEW = 'review';

    public const UNDER_REVIEW = 'under_review';

    public const PAUSED = 'paused';

    public const SUSPENDED = 'suspended';

    // At-risk once a rate reaches this share of its pause limit.
    private const AT_RISK_SHARE = 0.8;

    public function report(User $user, bool $withSeries = true): array
    {
        $t = SendingThresholds::all();
        // The same evidence the rules use: nothing from before the last
        // lifted pause or review counts (SuppressionService::evidenceSince).
        $evidenceSince = SuppressionService::evidenceSince($user);
        $since = SuppressionService::windowSince($evidenceSince);

        $base = fn (): Builder => SendLog::query()->where('user_id', $user->id)->notSandbox();
        $life = fn (): Builder => $base()->when($evidenceSince, fn ($q) => $q->where('created_at', '>=', $evidenceSince));

        // --- Window (what reacts quickly) ---------------------------------
        $wSent = $base()->where('created_at', '>=', $since)->sent()->count();
        $wBounces = $base()->where('created_at', '>=', $since)->hardBounced()->count();
        $wComplaints = $base()->where('created_at', '>=', $since)->where('status', 'complained')->count();

        // --- Lifetime (since the last lift) -------------------------------
        $lSent = $life()->sent()->count();
        $lBounces = $life()->hardBounced()->count();
        $lComplaints = $life()->where('status', 'complained')->count();
        $lifeLabel = $evidenceSince ? 'Since '.$evidenceSince->format('j M Y') : 'All time';

        $flagged = SecurityEvent::where('user_id', $user->id)->where('event', 'abuse.flagged')
            ->where('created_at', '>=', now()->subDays($t['flag_lookback_days']))->count();

        $blockedRecipients = $base()->where('created_at', '>=', now()->subDays(7))
            ->where('status', 'rejected')->where('error', 'like', 'recipient_suppressed%')->count();

        $metrics = [
            $this->rateMetric('complaint_rate_window', 'Spam complaint rate', "Last {$t['window_hours']} hours", $wComplaints, $wSent,
                $t['complaint_rate'], $t['window_min_volume'], $t['min_complaints_to_pause'], $t['pause_min_volume'], 'complaint-rate', 'complaints', $user->onProbation()),
            $this->rateMetric('bounce_rate_window', 'Hard-bounce rate', "Last {$t['window_hours']} hours", $wBounces, $wSent,
                $t['bounce_rate'], $t['window_min_volume'], $t['window_min_bounces'], $t['bounce_rate']['pause_min_volume'], 'bounce-rate', 'hard bounces', $user->onProbation()),
            $this->rateMetric('complaint_rate_lifetime', 'Spam complaint rate', $lifeLabel, $lComplaints, $lSent,
                $t['complaint_rate'], $t['lifetime_min_volume'], $t['min_complaints_to_pause'], $t['pause_min_volume'], 'complaint-rate', 'complaints', $user->onProbation()),
            $this->rateMetric('bounce_rate_lifetime', 'Hard-bounce rate', $lifeLabel, $lBounces, $lSent,
                $t['bounce_rate'], $t['lifetime_min_volume'], $t['window_min_bounces'], $t['bounce_rate']['pause_min_volume'], 'bounce-rate', 'hard bounces', $user->onProbation()),
        ];

        // A pause or suspension outranks a review; a review still shows.
        $open = AccountRestriction::where('user_id', $user->id)->whereNull('lifted_at')->latest('id')->get();
        $restriction = $open->first(fn (AccountRestriction $r) => in_array($r->type, AccountRestriction::BLOCKING, true)) ?? $open->first();
        $appeal = $restriction
            ? Appeal::where('restriction_id', $restriction->id)->latest('id')->first()
            : null;

        $status = $this->status($user, $metrics, $flagged, $restriction);

        $report = [
            'status' => $status,
            'score' => $this->score($metrics),
            'summary' => $this->summary($status, $metrics, $flagged),
            'metrics' => $metrics,
            'signals' => [
                'flagged_content_7d' => [
                    'label' => 'Messages flagged by the phishing check',
                    'value' => $flagged,
                    'window' => "Last {$t['flag_lookback_days']} days",
                    'status' => $flagged > 0 ? self::AT_RISK : self::HEALTHY,
                    'note' => $flagged > 0
                        ? 'While a flag is active, a single spam complaint pauses sending.'
                        : 'No content flags.',
                    'docs_anchor' => 'content-flags',
                ],
                'suppressed_attempts_7d' => [
                    'label' => 'Sends to suppressed addresses',
                    'value' => $blockedRecipients,
                    'window' => 'Last 7 days',
                    'status' => $blockedRecipients >= 50 ? self::WARNING : self::HEALTHY,
                    'note' => $blockedRecipients > 0
                        ? 'Your list still contains addresses that bounced or complained. Remove them at the source.'
                        : 'Your lists are not hitting suppressed addresses.',
                    'docs_anchor' => 'suppressions',
                ],
                'suppressions_total' => [
                    'label' => 'Suppressed addresses',
                    'value' => $user->suppressions()->count(),
                    'window' => 'All time',
                    'status' => self::HEALTHY,
                    'note' => 'Addresses that bounced or complained. We never send to them again.',
                    'docs_anchor' => 'suppressions',
                ],
            ],
            'volume' => [
                'day' => ['used' => QuotaCounter::currentDayCount($user), 'limit' => $user->effectiveDailyLimit()],
                'month' => ['used' => QuotaCounter::currentMonthCount($user), 'limit' => $user->effectiveMonthlyLimit()],
                'probation' => $user->onProbation()
                    ? ['daily_limit' => (int) $user->probation_daily_limit, 'until' => $user->probation_until?->toIso8601String()]
                    : null,
            ],
            'thresholds' => $t,
            'restriction' => $restriction?->presentPublic(),
            'appeal' => $appeal ? [
                'id' => $appeal->id,
                'reference' => $appeal->reference,
                'status' => $appeal->status,
                'created_at' => $appeal->created_at?->toIso8601String(),
            ] : null,
            'docs_url' => DashboardUrl::public('/policies/sending-health'),
            'generated_at' => now()->toIso8601String(),
        ];

        if ($withSeries) {
            $report['series'] = $this->series($user, 7);
        }

        return $report;
    }

    /** The compact form stored on a restriction / appeal and returned by the overview. */
    public function snapshot(User $user): array
    {
        $r = $this->report($user, false);

        return [
            'status' => $r['status'],
            'score' => $r['score'],
            'metrics' => array_map(fn ($m) => array_intersect_key($m, array_flip(['key', 'value', 'count', 'sample', 'evaluated', 'status'])), $r['metrics']),
            'flagged_content_7d' => $r['signals']['flagged_content_7d']['value'],
            'suppressed_attempts_7d' => $r['signals']['suppressed_attempts_7d']['value'],
            'taken_at' => $r['generated_at'],
        ];
    }

    /** Overview card / MCP: status + the one line that matters. */
    public function summaryFor(User $user): array
    {
        $r = $this->report($user, false);

        return [
            'status' => $r['status'],
            'score' => $r['score'],
            'summary' => $r['summary'],
            'restriction' => $r['restriction'] ? [
                'type' => $r['restriction']['type'],
                'explanation' => $r['restriction']['explanation'],
            ] : null,
            'health_url' => DashboardUrl::to('/health'),
        ];
    }

    /**
     * @param  array{limit: float, warn_at: float, pause_limit: float}  $th
     */
    protected function rateMetric(string $key, string $label, string $window, int $count, int $sample, array $th, int $minSample, int $minCount, int $pauseMinSample, string $anchor, string $noun, bool $probation = false): array
    {
        $rate = $sample > 0 ? $count / $sample : 0.0;
        $evaluated = $sample >= $minSample;

        // How many more events (at today's volume) would open a review: the
        // rule is count >= minCount AND count / sample > limit.
        $tripAt = max($minCount, (int) floor($th['limit'] * max($sample, 1)) + 1);
        $remaining = max(0, $tripAt - $count);
        $pauses = ($sample >= $pauseMinSample && $rate > $th['pause_limit'] && $count >= ($th['pause_min_count'] ?? $minCount))
            || (isset($th['severe_limit']) && $evaluated && $rate >= $th['severe_limit'] && $count >= $th['severe_min_count']);

        $status = match (true) {
            ! $evaluated => self::HEALTHY,
            $pauses => self::PAUSED,
            $rate > $th['limit'] && $count >= $minCount => self::REVIEW,
            $rate >= $th['limit'] * self::AT_RISK_SHARE => self::AT_RISK,
            $rate >= $th['warn_at'] => self::WARNING,
            default => self::HEALTHY,
        };

        $pausePct = rtrim(rtrim(number_format($th['pause_limit'] * 100, 2), '0'), '.').'%';
        $headroom = match (true) {
            ! $evaluated => sprintf('Checked once you have sent %s messages in this window (%s so far).', number_format($minSample), number_format($sample)),
            $pauses => 'Over the pause limit.',
            $remaining === 0 => $sample >= $pauseMinSample
                ? "Over the limit: the account is under review. Over {$pausePct}, sending pauses automatically."
                : (isset($th['severe_limit'])
                    ? sprintf('Over the limit: the account is under review. Sending continues while we review it, but at %s%% or more on %d+ %s it pauses automatically.',
                        rtrim(rtrim(number_format($th['severe_limit'] * 100, 2), '0'), '.'), $th['severe_min_count'], $noun)
                    : 'Over the limit: the account is under review. Sending continues while we review it.'),
            // On probation the published limit IS the pause limit (SuppressionService).
            $probation => sprintf("%s more %s at today's volume would pause sending (you are on probation).", number_format($remaining), $noun),
            default => sprintf("%s more %s at today's volume would open a review.", number_format($remaining), $noun),
        };

        return [
            'key' => $key,
            'label' => $label,
            'window' => $window,
            'value' => round($rate, 6),
            'count' => $count,
            'sample' => $sample,
            'min_sample' => $minSample,
            'evaluated' => $evaluated,
            'warn_at' => $th['warn_at'],
            'limit' => $th['limit'],
            'pause_limit' => $th['pause_limit'],
            'pause_min_sample' => $pauseMinSample,
            'status' => $status,
            'remaining_before_pause' => $evaluated ? $remaining : null,
            'headroom' => $headroom,
            'docs_anchor' => $anchor,
        ];
    }

    protected function status(User $user, array $metrics, int $flagged, ?AccountRestriction $restriction = null): string
    {
        if ($user->isSuspended()) {
            return self::SUSPENDED;
        }
        if ($user->is_paused) {
            return self::PAUSED;
        }
        if ($restriction?->type === AccountRestriction::REVIEW) {
            return self::UNDER_REVIEW;
        }

        $statuses = array_column($metrics, 'status');
        if (array_intersect([self::PAUSED, self::REVIEW, self::AT_RISK], $statuses) || $flagged > 0) {
            return self::AT_RISK;
        }

        return in_array(self::WARNING, $statuses, true) ? self::WARNING : self::HEALTHY;
    }

    /** 100 = nothing near a limit, 0 = at or over one. Only evaluated metrics count. */
    protected function score(array $metrics): int
    {
        $worst = 0.0;
        foreach ($metrics as $m) {
            if ($m['evaluated'] && $m['limit'] > 0) {
                $worst = max($worst, $m['value'] / $m['limit']);
            }
        }

        return (int) max(0, min(100, round(100 * (1 - $worst))));
    }

    protected function summary(string $status, array $metrics, int $flagged): string
    {
        return match ($status) {
            self::SUSPENDED => 'Your account is suspended. You can review the reason and submit an appeal.',
            self::PAUSED => 'Sending is paused. Review the reason below and submit an appeal once you have fixed it.',
            self::UNDER_REVIEW => 'Your account is under review. Sending continues - fix the metric over the limit before we decide on a pause.',
            self::AT_RISK => $flagged > 0 && ! in_array(self::AT_RISK, array_column($metrics, 'status'), true)
                ? 'A message was flagged by our phishing check. One spam complaint now pauses sending.'
                : 'You are close to a limit. Act on the metrics marked at risk now.',
            self::WARNING => 'A metric has passed the warning level. Clean your list before it reaches the limit.',
            default => 'Everything is within the limits.',
        };
    }

    /** Daily sent / hard bounces / complaints for the last $days days (app timezone). */
    public function series(User $user, int $days): array
    {
        $start = CarbonImmutable::today()->subDays($days - 1);

        $group = function (Builder $q) use ($start): array {
            return $q->where('created_at', '>=', $start)
                ->select(DB::raw('date(created_at) as d'), DB::raw('count(*) as c'))
                ->groupBy(DB::raw('date(created_at)'))
                ->pluck('c', 'd')
                ->mapWithKeys(fn ($c, $d) => [substr((string) $d, 0, 10) => (int) $c])
                ->all();
        };

        $base = fn (): Builder => SendLog::query()->where('user_id', $user->id)->notSandbox();
        $sent = $group($base()->sent());
        $bounces = $group($base()->hardBounced());
        $complaints = $group($base()->where('status', 'complained'));

        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $start->addDays($i)->toDateString();
            $out[] = [
                'date' => $d,
                'sent' => $sent[$d] ?? 0,
                'bounces' => $bounces[$d] ?? 0,
                'complaints' => $complaints[$d] ?? 0,
            ];
        }

        return $out;
    }
}
