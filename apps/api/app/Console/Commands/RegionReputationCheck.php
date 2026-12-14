<?php

namespace App\Console\Commands;

use App\Models\SendLog;
use App\Support\SesRegions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Every 15 minutes: the combined hard-bounce and complaint rate of EVERY
 * customer in each SES region over the last 24 hours. AWS judges the account
 * per region, and on 2026-12-05 several customers each under their own limits
 * together put us-east-1 at 27.9% and got it restricted. Warns to Slack
 * (Log::warning) with the worst senders, once per region per 6 hours.
 */
class RegionReputationCheck extends Command
{
    protected $signature = 'platform:region-reputation {--hours=24} {--dry-run : Print, never warn}';

    protected $description = 'Warn when a whole SES region nears the AWS bounce or complaint limits';

    public function handle(): int
    {
        $cfg = config('sending.region_alert');
        $since = now()->subHours((int) $this->option('hours'));
        $alerts = 0;

        foreach (array_keys(SesRegions::all()) as $region) {
            $q = fn () => SendLog::query()->notSandbox()->inRegion($region)->where('send_logs.created_at', '>=', $since);
            $sent = $q()->sent()->count();
            if ($sent === 0) {
                continue;
            }
            $bounces = $q()->hardBounced()->count();
            $complaints = $q()->where('status', 'complained')->count();
            $bRate = $bounces / $sent;
            $cRate = $complaints / $sent;

            $this->line(sprintf('%s: %d sent, %d hard bounces (%.2f%%), %d complaints (%.3f%%)', $region, $sent, $bounces, $bRate * 100, $complaints, $cRate * 100));

            if ($sent < (int) $cfg['min_sent'] || ($bRate <= (float) $cfg['bounce_rate'] && $cRate <= (float) $cfg['complaint_rate'])) {
                continue;
            }

            $alerts++;
            $worst = $q()->hardBounced()
                ->select('user_id', DB::raw('count(*) as n'))
                ->groupBy('user_id')->orderByDesc('n')->limit(5)
                ->pluck('n', 'user_id')->all();

            $line = sprintf('region-reputation: %s at %.2f%% hard bounces / %.3f%% complaints on %d sends in %dh - worst senders (user => bounces): %s',
                $region, $bRate * 100, $cRate * 100, $sent, (int) $this->option('hours'), json_encode($worst));
            $this->warn($line);

            if (! $this->option('dry-run') && Cache::add("region-reputation:{$region}", now()->toDateTimeString(), now()->addHours(6))) {
                Log::warning($line, ['region' => $region, 'sent' => $sent, 'bounces' => $bounces, 'complaints' => $complaints, 'worst' => $worst]);
            }
        }

        $this->info("{$alerts} region(s) over threshold.");

        return self::SUCCESS;
    }
}
