<?php

namespace App\Support;

use App\Exceptions\SendRejected;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The one email listing behind GET /v1/emails and the MCP list_emails tool:
 * newest first, keyset-paginated on id (the (user_id, id) index), so a walk
 * stays stable while new sends arrive.
 */
class EmailQuery
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string', 'max:64'],
            // accepted also returns delayed rows (in transit either way); failed also returns rejected.
            'status' => ['nullable', Rule::in(['queued', 'accepted', 'delayed', 'delivered', 'bounced', 'complained', 'failed', 'rejected'])],
            // name or name:value - both halves in SES's tag charset, which is
            // what keeps the JSON path scopeWithTag builds safe.
            'tag' => ['nullable', 'string', 'max:513', 'regex:/^[A-Za-z0-9_-]{1,256}(:[A-Za-z0-9_-]{1,256})?$/'],
            'to' => ['nullable', 'string', 'email'],
            'from' => ['nullable', 'string', 'email'],
            // since/until, not from/to: `to` already means the recipient here.
            'since' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
        ];
    }

    /**
     * @param  array<string, mixed>  $q  already validated against rules()
     * @param  int|null  $domainId  a domain-bound API key's domain: only its mail is listed
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_cursor: ?string}
     *
     * @throws SendRejected on a malformed cursor
     */
    public static function page(User $account, array $q, ?int $domainId = null): array
    {
        $limit = (int) ($q['limit'] ?? 20);

        $after = null;
        if (! empty($q['cursor'])) {
            $raw = base64_decode($q['cursor'], true);
            if ($raw === false || $raw === '' || ! ctype_digit($raw)) {
                throw SendRejected::invalidCursor();
            }
            $after = (int) $raw;
        }

        $tag = isset($q['tag']) ? array_pad(explode(':', $q['tag'], 2), 2, null) : null;

        $rows = $account->sendLogs()
            ->when($domainId, fn ($b) => $b->where('domain_id', $domainId))
            ->when($after, fn ($b) => $b->where('id', '<', $after))
            ->when(! empty($q['status']), fn ($b) => $b->statusFilter($q['status']))
            ->when($tag, fn ($b) => $b->withTag($tag[0], $tag[1]))
            ->when(! empty($q['to']), fn ($b) => $b->whereRaw('LOWER(to_address) = ?', [strtolower($q['to'])]))
            ->when(! empty($q['from']), fn ($b) => $b->whereRaw('LOWER(from_address) = ?', [strtolower($q['from'])]))
            ->when(! empty($q['since']), fn ($b) => $b->where('created_at', '>=', Carbon::parse($q['since'])))
            ->when(! empty($q['until']), function ($b) use ($q) {
                // A bare date means the whole of that day.
                $until = Carbon::parse($q['until']);

                return preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['until'])
                    ? $b->where('created_at', '<', $until->addDay()->startOfDay())
                    : $b->where('created_at', '<=', $until);
            })
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return [
            'data' => $rows->map->presentPublic()->values()->all(),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? base64_encode((string) $rows->last()->id) : null,
        ];
    }
}
