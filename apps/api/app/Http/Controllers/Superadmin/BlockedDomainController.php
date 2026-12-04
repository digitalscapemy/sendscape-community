<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Models\BlockedDomain;
use App\Models\User;
use App\Rules\NotDisposableEmail;
use App\Services\DomainBlocklist;
use App\Services\SecurityLog;
use App\Support\SuspensionCategories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The two domain blocklists (DomainBlocklist): `kind=email` (signup
 * addresses, the Users > Email domains page) and `kind=sending` (sending
 * domains, the Deliverability > Blocked domains page). Add, lift, and deal
 * with the accounts that were already in before the block - a block only
 * stops NEW signups / sending domains, so matches() and suspendMatches() are
 * the clean-up half.
 */
class BlockedDomainController extends Controller
{
    use PerPage;

    public function __construct(protected DomainBlocklist $blocklist) {}

    public function index(Request $request): JsonResponse
    {
        $search = DomainBlocklist::normalize((string) $request->string('search'));
        $kind = $this->kind($request);

        $bans = BlockedDomain::query()
            ->with('blockedBy:id,name')
            ->where('kind', $kind)
            ->when($search !== '', fn ($q) => $q->where('domain', 'like', '%'.$search.'%'))
            ->latest()
            ->latest('id');

        if ($kind !== DomainBlocklist::KIND_EMAIL) {
            return response()->json($bans->paginate($this->perPage($request, 25))->through(fn (BlockedDomain $b) => $this->banRow($b)));
        }

        return response()->json($this->emailIndex($request, $bans, $search));
    }

    /**
     * Users > Email domains lists the operator's bans AND every throwaway
     * provider (NotDisposableEmail: our list + the community list) in one
     * table, bans first. `source=ban|throwaway` narrows it; `counts` feeds
     * the filter tabs. The throwaway list lives in memory (~10k entries), so
     * the merged page is cut by hand.
     */
    private function emailIndex(Request $request, $bans, string $search): array
    {
        $source = in_array($request->query('source'), ['ban', 'throwaway'], true) ? $request->query('source') : 'all';
        $perPage = $this->perPage($request, 25);
        $page = max(1, (int) $request->query('page', 1));
        $offset = ($page - 1) * $perPage;

        NotDisposableEmail::domains();
        $own = array_fill_keys(array_keys(NotDisposableEmail::ownDomains()), 'own');
        $throwaway = $own + array_fill_keys(array_keys(NotDisposableEmail::communityDomains()), 'community');
        $names = array_keys($throwaway);

        if ($search !== '') {
            $names = array_values(array_filter($names, fn ($d) => str_contains($d, $search)));
        }

        sort($names, SORT_STRING);

        $banCount = (clone $bans)->count();
        $useBans = $source !== 'throwaway';
        $useThrowaway = $source !== 'ban';
        $total = ($useBans ? $banCount : 0) + ($useThrowaway ? count($names) : 0);

        $rows = [];

        if ($useBans && $offset < $banCount) {
            foreach ((clone $bans)->skip($offset)->take($perPage)->get() as $b) {
                $rows[] = $this->banRow($b);
            }
        }

        if ($useThrowaway && count($rows) < $perPage) {
            $start = max(0, $offset - ($useBans ? $banCount : 0));
            $allowed = NotDisposableEmail::allowed();

            foreach (array_slice($names, $start, $perPage - count($rows)) as $d) {
                $rows[] = [
                    'id' => 'throwaway:'.$d,
                    'type' => 'throwaway',
                    'kind' => DomainBlocklist::KIND_EMAIL,
                    'domain' => $d,
                    'source' => $throwaway[$d],
                    'allowed' => NotDisposableEmail::allowedEntry($d) !== null,
                    'allowed_reason' => $allowed[$d]['reason'] ?? null,
                    'matching_users' => $this->emailUsers($d)->count(),
                ];
            }
        }

        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'data' => $rows,
            'current_page' => $page,
            'last_page' => $lastPage,
            'per_page' => $perPage,
            'total' => $total,
            'from' => $rows ? $offset + 1 : null,
            'to' => $rows ? $offset + count($rows) : null,
            'counts' => [
                'ban' => $banCount,
                'throwaway' => count($names),
            ],
        ];
    }

    private function banRow(BlockedDomain $b): array
    {
        return $b->present() + [
            'type' => 'ban',
            'matching_users' => $this->blocklist->matchingUsers($b)->count(),
        ];
    }

    private function emailUsers(string $d)
    {
        return $this->blocklist->matchingUsers((new BlockedDomain)->forceFill(['domain' => $d, 'kind' => DomainBlocklist::KIND_EMAIL]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::in(DomainBlocklist::KINDS)],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $domain = DomainBlocklist::normalize($data['domain']);

        if (! DomainBlocklist::isValid($domain)) {
            throw ValidationException::withMessages(['domain' => 'Enter a domain such as example.com.']);
        }

        $row = $this->blocklist->block($domain, $data['kind'], $data['reason'] ?? null, $request->user());

        if ($row->wasRecentlyCreated) {
            app(SecurityLog::class)->record('admin.domain_blocked', null, ['domain' => $row->domain, 'kind' => $row->kind, 'reason' => $row->reason]);
        }

        return response()->json(['data' => $row->load('blockedBy:id,name')->present() + [
            'matching_users' => $this->blocklist->matchingUsers($row)->count(),
        ]], $row->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(BlockedDomain $blockedDomain): JsonResponse
    {
        app(SecurityLog::class)->record('admin.domain_unblocked', null, ['domain' => $blockedDomain->domain, 'kind' => $blockedDomain->kind]);

        $blockedDomain->delete();

        return response()->json(['data' => true]);
    }

    /** Accounts already caught by this entry, with what matched. */
    public function matches(BlockedDomain $blockedDomain): JsonResponse
    {
        $d = $blockedDomain->domain;

        $page = $this->blocklist->matchingUsers($blockedDomain)
            ->with(['domains' => fn ($q) => $q->where(fn ($w) => $w->where('domain', $d)->orWhere('domain', 'like', '%.'.$d))->select('id', 'user_id', 'domain')])
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($page->through(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'created_at' => $u->created_at?->toIso8601String(),
            'suspended_at' => $u->suspended_at?->toIso8601String(),
            'is_superadmin' => (bool) $u->is_superadmin,
            'domains' => $u->domains->pluck('domain')->values(),
        ]));
    }

    /**
     * Suspend every match in one go - the point of the tool when a spammer
     * has already opened dozens of accounts. Same effect per account as
     * UserController::suspend; superadmins and the operator are skipped.
     */
    public function suspendMatches(Request $request, BlockedDomain $blockedDomain): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            // A blocklist sweep is a spam wave unless the operator says otherwise.
            'category' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', SuspensionCategories::ALL)],
        ]);

        $category = $data['category'] ?? SuspensionCategories::SPAM;

        $count = 0;

        $this->blocklist->matchingUsers($blockedDomain)
            ->whereNull('suspended_at')
            ->where('is_superadmin', false)
            ->whereKeyNot($request->user()->id)
            ->chunkById(100, function ($users) use ($data, $category, $blockedDomain, &$count) {
                foreach ($users as $user) {
                    $user->forceFill(User::suspendAttributes($data['reason'], $category, [
                        'source' => 'blocklist',
                        'blocked_domain' => $blockedDomain->domain,
                        'kind' => $blockedDomain->kind,
                    ]))->save();
                    $user->tokens()->delete();
                    app(SecurityLog::class)->record('admin.suspended', $user, ['reason' => $data['reason'], 'category' => $category]);
                    $count++;
                }
            });

        return response()->json(['data' => ['suspended' => $count]]);
    }

    private function kind(Request $request): string
    {
        $kind = (string) $request->query('kind', DomainBlocklist::KIND_SENDING);

        if (! in_array($kind, DomainBlocklist::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Unknown list.']);
        }

        return $kind;
    }
}
