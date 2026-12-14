<?php

namespace App\Http\Controllers;

use App\Support\DeliverabilityInsights;
use App\Http\Controllers\Concerns\PerPage;
use App\Models\SendLog;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SendLogController extends Controller
{
    use PerPage;

    /** Export ceiling. Above this, narrow the filters. */
    public const EXPORT_MAX_ROWS = 100000;

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->filtered($request)->latest()->paginate($this->perPage($request, 50)));
    }

    public function show(Request $request, SendLog $sendLog): JsonResponse
    {
        abort_unless($sendLog->user_id === $request->account()->id, 404);

        // The drawer: the row plus its SES timeline (delivered, delayed,
        // bounced, opened, clicked...), oldest first.
        return response()->json(['data' => $sendLog->toArray() + [
            'events' => $sendLog->events->map->present()->values()->all(),
        ]]);
    }

    /**
     * GET /send-logs/{id}/insights - Deliverability Insights (Resend's
     * checklist): fixes ("attention") and recommendations ("improvements")
     * for this message, from the snapshot taken at send time plus the
     * sending domain's live DNS.
     */
    public function insights(Request $request, SendLog $sendLog): JsonResponse
    {
        abort_unless($sendLog->user_id === $request->account()->id, 404);

        return response()->json(['data' => DeliverabilityInsights::checks($sendLog, $sendLog->domain)]);
    }

    /**
     * GET /send-logs/export.csv - the current filter set, newest first, as
     * CSV. Streamed in id chunks so a large export never holds the whole
     * result in memory; the column set is the public presenter's, flattened.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->filtered($request);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'message_id', 'status', 'from', 'to', 'cc', 'bcc', 'reply_to', 'subject', 'tags', 'channel', 'error', 'created_at', 'last_event_at', 'bounce_type', 'opened_at', 'clicked_at', 'open_count', 'click_count']);

            $n = 0;
            foreach ($query->lazyByIdDesc(1000) as $log) {
                if (++$n > self::EXPORT_MAX_ROWS) {
                    break;
                }
                $p = $log->presentPublic();
                fputcsv($out, array_map([$this, 'csvSafe'], [
                    $p['id'], $p['message_id'], $p['status'], $p['from'],
                    implode(';', $p['to']), implode(';', $p['cc']), implode(';', $p['bcc']), implode(';', $p['reply_to']),
                    $p['subject'], implode(';', array_map(fn ($t) => "{$t['name']}={$t['value']}", $p['tags'])),
                    $p['channel'], $p['error'], $p['created_at'], $p['last_event_at'],
                    $p['bounce_type'], $p['opened_at'], $p['clicked_at'], $p['open_count'], $p['click_count'],
                ]));
            }

            fclose($out);
        }, 'send-logs-'.now()->format('Ymd-Hi').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** The shared filter chain behind the list and the export. */
    protected function filtered(Request $request): HasMany
    {
        $request->validate([
            'domain_id' => 'sometimes|integer',
            'from' => 'sometimes|date_format:Y-m-d',
            'to' => 'sometimes|date_format:Y-m-d',
        ]);

        // The builder is already scoped to the caller, so a domain_id that
        // belongs to someone else simply returns an empty page.
        return $request->account()->sendLogs()
            ->when($request->filled('status'), fn ($q) => $q->statusFilter((string) $request->string('status')))
            ->when($request->filled('search'), fn ($q) => $q->where('to_address', 'like', '%'.$request->string('search').'%'))
            ->when($request->filled('domain_id'), fn ($q) => $q->where('domain_id', $request->integer('domain_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', Carbon::parse($request->string('from'))->startOfDay()))
            // Half-open at the end so the "to" day itself is included, matching
            // StatsController - created_at is a naive MYT string, never whereDate.
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', Carbon::parse($request->string('to'))->addDay()->startOfDay()));
    }

    /**
     * Spreadsheet formula injection: subjects and addresses are customer
     * input, and a cell starting with = + - @ (or a tab/CR) executes in
     * Excel/Sheets. A leading apostrophe makes it text.
     */
    public static function csvSafe(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            return "'".$value;
        }

        return $value;
    }
}
