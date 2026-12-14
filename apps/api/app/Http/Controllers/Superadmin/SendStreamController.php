<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Models\DeferredSend;
use App\Models\SendStream;
use App\Services\BulkGate;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Superadmin > Bulk sends: the blasts the bulk guard saw (App\Services\
 * BulkGate, sends:bulk-watch). A held stream waits here: release lets its
 * queued mail go, cancel refuses it with the quota refunded.
 */
class SendStreamController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', '');
        $streams = SendStream::query()->with('user:id,name,email')
            ->when($status === 'active', fn ($q) => $q->whereIn('status', SendStream::ACTIVE))
            ->when($status !== '' && $status !== 'active', fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate($this->perPage($request, 25))
            ->through(fn (SendStream $s) => $s->present() + ['queued' => $this->queued($s)]);

        return response()->json($streams->toArray() + [
            'counts' => [
                'held' => SendStream::where('status', 'held')->count(),
                'active' => SendStream::whereIn('status', SendStream::ACTIVE)->count(),
            ],
        ]);
    }

    public function release(Request $request, SendStream $stream): JsonResponse
    {
        abort_unless(in_array($stream->status, ['staged', 'held', 'passed'], true), 409, 'Only a staged or held bulk send can be released.');

        $stream->forceFill(['status' => 'released', 'last_seen_at' => now()])->save();
        app(SecurityLog::class)->record('admin.bulk_released', $stream->user, ['stream_id' => $stream->id], $request->user());

        return response()->json(['data' => $stream->fresh('user')->present()]);
    }

    public function cancel(Request $request, SendStream $stream, BulkGate $gate): JsonResponse
    {
        abort_unless(in_array($stream->status, ['staged', 'held', 'passed'], true), 409, 'Only a staged or held bulk send can be cancelled.');

        $stream->forceFill(['status' => 'cancelled'])->save();
        $cancelled = $gate->cancelQueued($stream);
        app(SecurityLog::class)->record('admin.bulk_cancelled', $stream->user, ['stream_id' => $stream->id, 'cancelled' => $cancelled], $request->user());

        return response()->json(['data' => $stream->fresh('user')->present() + ['cancelled' => $cancelled]]);
    }

    /** Sends of this stream still waiting. The deferred table is small; payloads are encrypted, so filtered in PHP. */
    protected function queued(SendStream $stream): int
    {
        if (! in_array($stream->status, ['staged', 'held'], true)) {
            return 0;
        }

        return DeferredSend::where('user_id', $stream->user_id)->get(['id', 'payload'])
            ->filter(fn (DeferredSend $d) => (int) ($d->payload['bulk_stream'] ?? 0) === $stream->id)
            ->count();
    }
}
