<?php

namespace App\Console\Commands;

use App\Mail\UsageDigest;
use App\Models\QuotaCounter;
use App\Models\User;
use App\Services\PlatformMailer;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The monthly usage summary.
 *
 * Runs DAILY, not monthly, because the period it reports on is the billing
 * anniversary month - a user anchored on the 15th runs 15th to 14th, so there
 * is no single calendar day on which everyone's month rolls over. Each run
 * picks up the users whose period just turned, and the dedupe key is the new
 * period's start date: a missed night self-heals on the next run, and a second
 * run the same day is a no-op. Same inequality-plus-done-guard idiom as
 * ProcessBilling.
 *
 * Reporting on the calendar month instead would print numbers that disagree
 * with the quota bars on the billing page, which are anchored.
 */
class SendUsageDigest extends Command
{
    protected $signature = 'platform:usage-digest';

    protected $description = 'Email each customer a summary of the billing month that just ended';

    public function handle(PlatformMailer $mailer): int
    {
        $sent = 0;
        $skipped = 0;

        User::query()
            ->whereNull('purged_at')
            ->where('notify_usage_digest', true)
            ->chunkById(200, function ($users) use ($mailer, &$sent, &$skipped) {
                foreach ($users as $user) {
                    // The period that just closed runs from the previous anchor
                    // to the current one. Both ends come from monthKey(), which
                    // already clamps short months (31st -> Feb 28), so neither
                    // date is ever computed by hand here.
                    $currentStart = Carbon::parse(QuotaCounter::monthKey($user));
                    $previousStart = Carbon::parse(
                        QuotaCounter::monthKey($user, $currentStart->copy()->subDay())
                    );

                    $stats = $this->periodStats($user, $previousStart, $currentStart);

                    // A digest of zeroes is spam, not a service.
                    if ($stats['sent'] === 0) {
                        $skipped++;

                        continue;
                    }

                    $sent += $mailer->send(
                        $user,
                        'digest.monthly_usage',
                        new UsageDigest($user, $previousStart, $currentStart, $stats),
                        'digest:'.$currentStart->toDateString(),
                    ) ? 1 : 0;
                }
            });

        $this->info("usage digest: {$sent} sent, {$skipped} skipped (no sends).");

        return self::SUCCESS;
    }

    /**
     * Mirrors StatsController::sends()'s aggregation shape.
     *
     * @return array<string, mixed>
     */
    protected function periodStats(User $user, Carbon $from, Carbon $to): array
    {
        $counts = $user->sendLogs()->notSandbox()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        // SendLog::sent() is the denominator everywhere else - rejected and
        // failed rows must never dilute a rate, which is the same rule the
        // kill switch obeys.
        $sent = $user->sendLogs()->notSandbox()->sent()->whereBetween('created_at', [$from, $to])->count();

        $delivered = (int) ($counts['delivered'] ?? 0);
        $bounced = (int) ($counts['bounced'] ?? 0);
        $complained = (int) ($counts['complained'] ?? 0);

        return [
            'sent' => $sent,
            'delivered' => $delivered,
            'bounced' => $bounced,
            'complained' => $complained,
            'delivery_rate' => $sent ? round($delivered / $sent, 4) : 0,
            'bounce_rate' => $sent ? round($bounced / $sent, 4) : 0,
            'complaint_rate' => $sent ? round($complained / $sent, 4) : 0,
            'quota_used' => (int) QuotaCounter::where('user_id', $user->id)
                ->where('period', 'month')
                ->where('period_key', $from->toDateString())
                ->value('count'),
            'quota_limit' => $user->effectiveMonthlyLimit(),
            'top_domain' => $this->topSendingDomain($user, $from, $to),
        ];
    }

    /**
     * The top SENDING domain, via the indexed domain_id.
     *
     * Not the top recipient domain: send_logs has no recipient-domain column,
     * and splitting to_address in SQL is not portable between SQLite and
     * Postgres. The sending domain is also the more actionable number.
     */
    protected function topSendingDomain(User $user, Carbon $from, Carbon $to): ?string
    {
        $row = $user->sendLogs()->notSandbox()
            ->whereBetween('created_at', [$from, $to])
            ->whereNotNull('domain_id')
            ->selectRaw('domain_id, count(*) as c')
            ->groupBy('domain_id')
            ->orderByDesc('c')
            ->first();

        return $row?->domain?->domain;
    }
}
