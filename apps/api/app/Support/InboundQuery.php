<?php

namespace App\Support;

use App\Exceptions\SendRejected;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The one received-email listing behind GET /v1/emails/receiving, the
 * dashboard and the MCP list_received_emails tool: newest first,
 * keyset-paginated on id like EmailQuery.
 */
class InboundQuery
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in(['received', 'dropped'])],
            'domain' => ['nullable', 'string', 'max:253'],
            'domain_id' => ['nullable', 'integer'],
            'to' => ['nullable', 'string', 'email'],
            'from' => ['nullable', 'string', 'email'],
            'search' => ['nullable', 'string', 'max:200'],
            'since' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
        ];
    }

    /**
     * @param  array<string, mixed>  $q  already validated against rules()
     * @param  ?int  $onlyDomainId  a domain-bound API key's domain
     */
    public static function query(User $account, array $q, ?int $onlyDomainId = null): Builder
    {
        return $account->inboundEmails()->getQuery()
            ->when($onlyDomainId, fn ($b) => $b->where('domain_id', $onlyDomainId))
            ->when(! empty($q['status']), fn ($b) => $b->where('status', $q['status']))
            ->when(! empty($q['domain']), fn ($b) => $b->where('domain', strtolower($q['domain'])))
            ->when(! empty($q['domain_id']), fn ($b) => $b->where('domain_id', (int) $q['domain_id']))
            // The JSON column holds lowercase addresses; a LIKE on its text
            // (CAST - Postgres has no LIKE on json) is portable, and
            // json_encode quotes each address so "a@b.c" never matches "xa@b.c".
            ->when(! empty($q['to']), fn ($b) => $b->whereRaw(
                "CAST(recipients AS TEXT) LIKE ? ESCAPE '\'",
                ['%"'.self::escapeLike(strtolower($q['to'])).'"%'],
            ))
            ->when(! empty($q['from']), fn ($b) => $b->where('from_address', strtolower($q['from'])))
            ->when(! empty($q['search']), function ($b) use ($q) {
                $term = '%'.self::escapeLike(mb_strtolower($q['search'])).'%';

                return $b->where(fn ($w) => $w
                    ->whereRaw("LOWER(subject) LIKE ? ESCAPE '\'", [$term])
                    ->orWhereRaw("LOWER(from_address) LIKE ? ESCAPE '\'", [$term])
                    ->orWhereRaw("LOWER(CAST(recipients AS TEXT)) LIKE ? ESCAPE '\'", [$term]));
            })
            ->when(! empty($q['since']), fn ($b) => $b->where('received_at', '>=', Carbon::parse($q['since'])))
            ->when(! empty($q['until']), function ($b) use ($q) {
                $until = Carbon::parse($q['until']);

                return preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['until'])
                    ? $b->where('received_at', '<', $until->addDay()->startOfDay())
                    : $b->where('received_at', '<=', $until);
            });
    }

    /**
     * @param  array<string, mixed>  $q
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_cursor: ?string}
     *
     * @throws SendRejected on a malformed cursor
     */
    public static function page(User $account, array $q, ?int $onlyDomainId = null): array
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

        $rows = self::query($account, $q, $onlyDomainId)
            ->when($after, fn ($b) => $b->where('id', '<', $after))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return [
            'data' => $rows->map->presentSummary()->values()->all(),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? base64_encode((string) $rows->last()->id) : null,
        ];
    }

    protected static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
