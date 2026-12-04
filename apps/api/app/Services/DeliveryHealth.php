<?php

namespace App\Services;

use App\Models\SendLog;
use Illuminate\Support\Carbon;

/**
 * "Accepted but never heard of again", per sending domain. A message SES
 * took should report delivered, delayed or bounced within minutes; a host
 * whose sends sit at `accepted` for hours has no feedback channel (the
 * news.acme-events.com orphan identity, 2026-09) - the one failure the
 * per-identity notification era could not see. Pure functions: scan() is
 * the query, alerts() the threshold, so the command and the superadmin card
 * share one truth and the tests need no Log facade.
 */
class DeliveryHealth
{
    public const MIN_TOTAL = 20;

    public const STUCK_SHARE = 0.25;

    public const STUCK_COUNT = 50;

    /**
     * Sent (SES-accepted, non-sandbox) messages created in [$from, $to),
     * grouped by the From host. The host split happens in PHP: SQL string
     * functions differ between SQLite and Postgres (see SendUsageDigest).
     *
     * @return array<int, array{host: string, total: int, stuck: int, delayed: int, delivered: int, bounced: int, complained: int, stuck_share: float}>
     */
    public function scan(Carbon $from, Carbon $to): array
    {
        $rows = SendLog::notSandbox()->sent()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->selectRaw('from_address, status, count(*) as c')
            ->groupBy('from_address', 'status')
            ->get();

        $hosts = [];
        foreach ($rows as $row) {
            $at = strrpos((string) $row->from_address, '@');
            $host = $at === false ? '(none)' : strtolower(substr((string) $row->from_address, $at + 1));
            $hosts[$host] ??= ['host' => $host, 'total' => 0, 'stuck' => 0, 'delayed' => 0, 'delivered' => 0, 'bounced' => 0, 'complained' => 0];
            $hosts[$host]['total'] += (int) $row->c;
            $bucket = match ($row->status) {
                'accepted' => 'stuck',
                'delayed', 'delivered', 'bounced', 'complained' => $row->status,
                default => null,
            };
            if ($bucket !== null) {
                $hosts[$host][$bucket] += (int) $row->c;
            }
        }

        foreach ($hosts as &$h) {
            $h['stuck_share'] = $h['total'] ? round($h['stuck'] / $h['total'], 4) : 0.0;
        }
        unset($h);

        usort($hosts, fn ($a, $b) => [$b['stuck_share'], $b['total']] <=> [$a['stuck_share'], $a['total']]);

        return array_values($hosts);
    }

    /**
     * Hosts worth waking someone for: enough volume to mean something, and
     * either a quarter of it blind or an absolute pile of it.
     *
     * @param  array<int, array<string, mixed>>  $rows  From scan().
     * @return array<int, array<string, mixed>>
     */
    public function alerts(array $rows, int $minTotal = self::MIN_TOTAL, float $share = self::STUCK_SHARE, int $stuck = self::STUCK_COUNT): array
    {
        return array_values(array_filter(
            $rows,
            fn (array $r) => $r['total'] >= $minTotal && ($r['stuck_share'] >= $share || $r['stuck'] >= $stuck),
        ));
    }
}
