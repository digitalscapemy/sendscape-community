<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Every customer's broadcasts, with how long each one took to send - the
 * operator view for spotting slow sends and who is driving queue time.
 *
 * Duration = started_at (send click / scheduler fire) -> sent_at (last chunk
 * done). Computed in PHP rather than SQL: date arithmetic differs between
 * SQLite and Postgres, and broadcast row counts are small.
 */
class BroadcastController extends Controller
{
    use PerPage;

    private const STATUSES = ['draft', 'scheduled', 'sending', 'paused', 'sent', 'failed'];

    private const GROUP_LIMIT = 50;

    public function index(Request $request): JsonResponse
    {
        $this->validateFilters($request);

        $page = $this->filtered($request)
            ->with(['user:id,name,email', 'domain' => fn ($q) => $q->withTrashed()->select('id', 'domain')])
            ->latest('id')
            ->paginate($this->perPage($request, 50));

        $page->through(fn (Broadcast $b) => $this->row($b));

        return response()->json($page);
    }

    /**
     * Totals for the filtered set plus a per-user or per-domain breakdown.
     * Only broadcasts that have finished count towards durations; one still
     * sending has no end yet.
     */
    public function summary(Request $request): JsonResponse
    {
        $this->validateFilters($request);
        $request->validate(['group' => 'sometimes|in:user,domain']);

        $group = $request->input('group', 'user');
        $column = $group === 'domain' ? 'domain_id' : 'user_id';

        $totals = $this->blankStats();
        $groups = [];

        $this->filtered($request)
            ->whereIn('status', ['sent', 'failed'])
            ->whereNotNull('started_at')
            ->whereNotNull('sent_at')
            ->select(['id', 'user_id', 'domain_id', 'started_at', 'sent_at', 'sent_count', 'status'])
            ->lazyById(500)
            ->each(function (Broadcast $b) use (&$totals, &$groups, $column) {
                $seconds = $b->durationSeconds() ?? 0;
                $this->accumulate($totals, $seconds, $b->sent_count);

                $key = $b->{$column};
                if ($key !== null) {
                    $groups[$key] ??= $this->blankStats();
                    $this->accumulate($groups[$key], $seconds, $b->sent_count);
                }
            });

        // Most total sending time first - that is who is occupying the queue.
        uasort($groups, fn ($a, $b) => $b['total_seconds'] <=> $a['total_seconds']);
        $groups = array_slice($groups, 0, self::GROUP_LIMIT, true);

        $labels = $this->labels($group, array_keys($groups));

        return response()->json(['data' => [
            'group' => $group,
            'totals' => $this->finish($totals),
            'groups' => collect($groups)
                ->map(fn ($stats, $id) => ['id' => $id, ...($labels[$id] ?? ['label' => "#{$id}", 'sub' => null]), ...$this->finish($stats)])
                ->values(),
        ]]);
    }

    private function validateFilters(Request $request): void
    {
        $request->validate([
            'status' => 'sometimes|in:all,'.implode(',', self::STATUSES),
            'user_id' => 'sometimes|integer',
            'domain_id' => 'sometimes|integer',
            'search' => 'sometimes|string|max:255',
            'from' => 'sometimes|date_format:Y-m-d',
            'to' => 'sometimes|date_format:Y-m-d',
        ]);
    }

    private function filtered(Request $request): Builder
    {
        $status = $request->input('status', 'all');
        $search = trim((string) $request->input('search', ''));

        return Broadcast::query()
            // "All" means broadcasts that went somewhere - drafts are noise here
            // and have their own tab.
            ->when($status === 'all', fn ($q) => $q->where('status', '!=', 'draft'))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('domain_id'), fn ($q) => $q->where('domain_id', $request->integer('domain_id')))
            ->when($search !== '', fn ($q) => $q->where(fn ($qq) => $qq
                ->where('subject', 'like', "%{$search}%")
                ->orWhere('from_address', 'like', "%{$search}%")))
            // Same half-open day window as the send log, on creation.
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', Carbon::parse($request->string('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', Carbon::parse($request->string('to'))->addDay()->startOfDay()));
    }

    private function row(Broadcast $b): array
    {
        $seconds = $b->durationSeconds();

        return [
            'id' => $b->id,
            'user' => $b->user ? ['id' => $b->user->id, 'name' => $b->user->name, 'email' => $b->user->email] : null,
            'domain' => $b->domain ? ['id' => $b->domain->id, 'domain' => $b->domain->domain] : null,
            'subject' => $b->subject,
            'from_address' => $b->from_address,
            'status' => $b->status,
            'total_recipients' => $b->total_recipients,
            'sent_count' => $b->sent_count,
            'failed_count' => $b->failed_count,
            'skipped_count' => $b->skipped_count,
            'error' => $b->error,
            'created_at' => $b->created_at,
            'scheduled_at' => $b->scheduled_at,
            'started_at' => $b->started_at,
            'finished_at' => in_array($b->status, ['sent', 'failed'], true) ? $b->sent_at : null,
            'duration_seconds' => $seconds,
            'per_minute' => $this->perMinute($b->sent_count, $seconds),
        ];
    }

    private function blankStats(): array
    {
        return ['broadcasts' => 0, 'emails_sent' => 0, 'total_seconds' => 0, 'max_seconds' => 0];
    }

    private function accumulate(array &$stats, int $seconds, int $sent): void
    {
        $stats['broadcasts']++;
        $stats['emails_sent'] += $sent;
        $stats['total_seconds'] += $seconds;
        $stats['max_seconds'] = max($stats['max_seconds'], $seconds);
    }

    private function finish(array $stats): array
    {
        return $stats + [
            'avg_seconds' => $stats['broadcasts'] ? (int) round($stats['total_seconds'] / $stats['broadcasts']) : null,
            'per_minute' => $this->perMinute($stats['emails_sent'], $stats['total_seconds']),
        ];
    }

    /** Emails per minute; null when there is no time to divide by. */
    private function perMinute(int $sent, ?int $seconds): ?float
    {
        return $seconds ? round($sent / ($seconds / 60), 1) : null;
    }

    /** @return array<int, array{label: string, sub: ?string}> */
    private function labels(string $group, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        if ($group === 'domain') {
            return Domain::withTrashed()->with('user:id,email')->whereIn('id', $ids)->get(['id', 'domain', 'user_id'])
                ->mapWithKeys(fn ($d) => [$d->id => ['label' => $d->domain, 'sub' => $d->user?->email]])
                ->all();
        }

        return User::whereIn('id', $ids)->get(['id', 'name', 'email'])
            ->mapWithKeys(fn ($u) => [$u->id => ['label' => $u->email, 'sub' => $u->name]])
            ->all();
    }
}
