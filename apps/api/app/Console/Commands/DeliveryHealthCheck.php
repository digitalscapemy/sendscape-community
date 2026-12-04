<?php

namespace App\Console\Commands;

use App\Services\DeliveryHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Hourly: sends from [now - lag - hours, now - lag) that are still `accepted`
 * per sending host, and a Slack warning (Log::warning reaches the slack
 * channel at LOG_SLACK_LEVEL=warning) for any host over the threshold - once
 * a day per host, deduped through the cache so a bad day is one message,
 * not twenty-four. The lag gives SES time to answer: a two-hour-old
 * `accepted` is normal, a day-old one is not.
 */
class DeliveryHealthCheck extends Command
{
    protected $signature = 'platform:delivery-health
                            {--hours=24 : Window length}
                            {--lag=2 : Hours to leave SES before a send counts as unanswered}
                            {--min=20 : Minimum sends per host before it can alert}
                            {--share=0.25 : Alert when this share is still accepted}
                            {--stuck=50 : ...or when this many are}
                            {--dry-run : Print the table, never warn}';

    protected $description = 'Warn about sending domains whose accepted mail never reports back';

    public function handle(DeliveryHealth $health): int
    {
        $to = now()->subHours((int) $this->option('lag'));
        $from = $to->copy()->subHours((int) $this->option('hours'));

        $rows = $health->scan($from, $to);
        $alerts = $health->alerts($rows, (int) $this->option('min'), (float) $this->option('share'), (int) $this->option('stuck'));

        $this->line(sprintf('Window %s -> %s (app time), %d host(s)', $from->toDateTimeString(), $to->toDateTimeString(), count($rows)));
        $this->table(
            ['host', 'sent', 'stuck (accepted)', 'delayed', 'delivered', 'bounced', 'complained', 'stuck %'],
            array_map(fn ($r) => [$r['host'], $r['total'], $r['stuck'], $r['delayed'], $r['delivered'], $r['bounced'], $r['complained'], round($r['stuck_share'] * 100, 1).'%'], $rows),
        );

        foreach ($alerts as $r) {
            $line = sprintf('delivery-health: %s: %d of %d sends still accepted after %dh (%.0f%%)', $r['host'], $r['stuck'], $r['total'], (int) $this->option('lag'), $r['stuck_share'] * 100);
            $this->warn($line);

            if ($this->option('dry-run')) {
                continue;
            }

            // Cache::add is the dedupe: only the first run in 24h wins.
            if (Cache::add("delivery-health:{$r['host']}", now()->toDateTimeString(), now()->addDay())) {
                Log::warning($line, ['host' => $r['host'], 'stuck' => $r['stuck'], 'total' => $r['total'], 'from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString()]);
            }
        }

        $this->info(sprintf('%d host(s) over threshold.', count($alerts)));

        return self::SUCCESS;
    }
}
