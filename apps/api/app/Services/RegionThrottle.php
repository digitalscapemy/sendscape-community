<?php

namespace App\Services;

use App\Contracts\SendPacing;
use Illuminate\Support\Facades\Cache;

/**
 * Paces every send to its region's SES quota (superadmin > Regions):
 * max_send_rate per second and max_24h_send per rolling 24 hours, both
 * counted in RECIPIENTS, the unit SES meters.
 *
 * Nothing here ever refuses a customer's email. A caller that gets a
 * non-null verdict waits or parks the message (SendCore::defer(),
 * SendBroadcastChunk re-dispatch) - the owner's rule: hitting our own
 * provider limit must never surface as a rejection to a client.
 *
 * Two classes of traffic share a region. BULK (broadcasts, automations) may
 * only use (100 - transactional_reserve_percent)% of each limit, so a big
 * campaign can never starve password resets and receipts.
 *
 * Counters live in the cache (CACHE_STORE=database in prod, atomic
 * increments): one-second buckets for the rate and hourly buckets summed
 * over the last 24 for the daily window - an approximation of SES's rolling
 * window that is never more than an hour generous. A region with no limits
 * set costs nothing: no counter is touched.
 */
class RegionThrottle
{
    public const TRANSACTIONAL = 'transactional';

    public const BULK = 'bulk';

    public const RATE = 'rate';

    public const DAILY = 'daily';

    public function __construct(protected RegionConfig $config) {}

    /**
     * Reserve $units for one send, waiting up to $waitMs for a per-second
     * slot. Null = go ahead; otherwise RATE or DAILY - the caller must not
     * send now.
     */
    public function acquire(?string $region, int $units, string $class = self::TRANSACTIONAL, int $waitMs = 0): ?string
    {
        $deadline = microtime(true) + $waitMs / 1000;

        while (true) {
            $verdict = $this->attempt($region, $units, $class);

            if ($verdict !== self::RATE || microtime(true) >= $deadline) {
                return $verdict;
            }

            // Sleep to just past the current second, when a fresh bucket opens.
            $toNextSecond = (int) ((1 - fmod(microtime(true), 1)) * 1_000_000);
            usleep(max(20_000, min($toNextSecond + 5_000, (int) (($deadline - microtime(true)) * 1_000_000))));
        }
    }

    /** One non-blocking try. */
    public function attempt(?string $region, int $units, string $class = self::TRANSACTIONAL): ?string
    {
        $limits = $this->limitsFor($region, $class);

        if ($limits['rate'] === null && $limits['daily'] === null) {
            return null;
        }

        $units = max(1, $units);

        if ($limits['daily'] !== null && $this->sentLast24h((string) $region) + $units > $limits['daily']) {
            return self::DAILY;
        }

        if ($limits['rate'] !== null) {
            $key = $this->secondKey((string) $region, time());
            Cache::add($key, 0, 10);
            $now = (int) Cache::increment($key, $units);

            // A single message bigger than the whole rate (50 recipients at
            // 14/s) still has to go out: let it through on an empty second.
            if ($now > $limits['rate'] && $now !== $units) {
                Cache::decrement($key, $units);

                return self::RATE;
            }
        }

        $hour = $this->hourKey((string) $region, time());
        Cache::add($hour, 0, 25 * 3600);
        Cache::increment($hour, $units);

        return null;
    }

    /** Hand units back after the provider refused the message. */
    public function release(?string $region, int $units): void
    {
        $limits = $this->limitsFor($region, self::TRANSACTIONAL);

        if ($limits['daily'] === null && $limits['rate'] === null) {
            return;
        }

        $hour = $this->hourKey((string) $region, time());
        if ((int) Cache::get($hour, 0) >= $units) {
            Cache::decrement($hour, $units);
        }
    }

    /** Recipients counted in the last 24 hourly buckets. */
    public function sentLast24h(string $region): int
    {
        $now = time();
        $keys = [];
        for ($h = 0; $h < 24; $h++) {
            $keys[] = $this->hourKey($region, $now - $h * 3600);
        }

        return (int) array_sum(array_map('intval', Cache::many($keys)));
    }

    /** Recipients in the current second (for the Regions page). */
    public function sentThisSecond(string $region): int
    {
        return (int) Cache::get($this->secondKey($region, time()), 0);
    }

    /** Seconds a caller parked by $verdict should wait before trying again. */
    public static function retryAfter(string $verdict): int
    {
        return in_array($verdict, [self::DAILY, SendPacing::HOURLY], true) ? 300 : 5;
    }

    /** @return array{rate: ?int, daily: ?int} */
    public function limitsFor(?string $region, string $class): array
    {
        $row = $this->config->forRegion((string) $region);
        $rate = $row['max_send_rate'] ?: null;
        $daily = $row['max_24h_send'] ?: null;

        if ($class === self::BULK) {
            $share = max(0, 100 - min(90, $row['transactional_reserve_percent'])) / 100;
            $rate = $rate !== null ? max(1, (int) floor($rate * $share)) : null;
            $daily = $daily !== null ? max(1, (int) floor($daily * $share)) : null;
        }

        return ['rate' => $rate, 'daily' => $daily];
    }

    protected function secondKey(string $region, int $at): string
    {
        return "throttle:s:{$region}:{$at}";
    }

    protected function hourKey(string $region, int $at): string
    {
        return "throttle:h:{$region}:".gmdate('YmdH', $at);
    }
}
