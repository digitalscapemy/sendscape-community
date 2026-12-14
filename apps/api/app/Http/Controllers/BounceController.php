<?php

namespace App\Http\Controllers;

use App\Models\SendLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Addresses that hard-bounced recently, one row per address (2026-12-05).
 *
 * This is the customer's own list to clean before they can send again: the
 * same rule the automatic pause uses (SendLog::scopeHardBounced), so what
 * they see here is what moved the rate. Soft bounces are not listed - they
 * are a full inbox, not a dead address. Sandbox sends never count.
 */
class BounceController extends Controller
{
    /** Hard bounces are listed for this many days. */
    public const WINDOW_DAYS = 30;

    /** Rows the dashboard shows; the CSV has everything in the window. */
    public const LIST_LIMIT = 200;

    public function index(Request $request): JsonResponse
    {
        $query = $this->query($request);

        return response()->json([
            'data' => (clone $query)->limit(self::LIST_LIMIT)->get()->map(fn ($r) => $this->present($r))->values(),
            // count() on a GROUP BY query counts the first group, not the groups: wrap it.
            'total' => DB::query()->fromSub($query, 'bounced')->count(),
            'window_days' => self::WINDOW_DAYS,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $query = $this->query($request);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['address', 'bounce_type', 'bounce_sub_type', 'bounces', 'last_bounced_at']);
            foreach ($query->cursor() as $row) {
                $p = $this->present($row);
                fputcsv($out, array_map([SendLogController::class, 'csvSafe'], [
                    $p['address'], $p['bounce_type'], $p['bounce_sub_type'], $p['bounces'], $p['last_bounced_at'],
                ]));
            }
            fclose($out);
        }, 'bounced-addresses-'.now()->format('Ymd-Hi').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * One row per address: the latest bounce type, how often it bounced in
     * the window, and when it last did. Hard bounces only.
     */
    private function query(Request $request)
    {
        return SendLog::query()
            ->where('user_id', $request->account()->id)
            ->notSandbox()
            ->hardBounced()
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->selectRaw('to_address as address')
            ->selectRaw('max(bounce_type) as bounce_type')
            ->selectRaw('max(bounce_sub_type) as bounce_sub_type')
            ->selectRaw('count(*) as bounces')
            ->selectRaw('max(created_at) as last_bounced_at')
            ->groupBy('to_address')
            ->orderByDesc('last_bounced_at');
    }

    private function present(object $row): array
    {
        return [
            'address' => $row->address,
            'bounce_type' => $row->bounce_type,
            'bounce_sub_type' => $row->bounce_sub_type,
            'bounces' => (int) $row->bounces,
            // Raw aggregates come back as strings, in the app's (MYT) zone.
            'last_bounced_at' => $row->last_bounced_at
                ? Carbon::parse($row->last_bounced_at, config('app.timezone'))->toIso8601String()
                : null,
        ];
    }
}
