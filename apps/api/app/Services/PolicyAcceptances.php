<?php

namespace App\Services;

use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Support\Policies;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records that an account agreed to the sending rules.
 *
 * One row per policy per checkpoint, carrying the version in force, the
 * person who ticked the box, their IP and browser - the evidence the Terms
 * point to. Written BEFORE the action it guards, so a domain that exists
 * always has an acceptance behind it.
 */
class PolicyAcceptances
{
    // notice = acknowledged an announced change in the dashboard (PolicyNotices).
    public const CONTEXTS = ['register', 'domain_add', 'mcp', 'operator', 'notice'];

    /**
     * @param  list<string>|null  $policies  null = what config says $context requires
     */
    public function record(User $account, ?User $actor, string $context, ?Request $request = null, ?string $domain = null, ?array $policies = null): void
    {
        $policies ??= Policies::requiredFor($context === 'mcp' || $context === 'operator' ? 'domain_add' : $context);
        $now = now();

        $rows = array_map(fn (string $key) => [
            'user_id' => $account->id,
            'actor_user_id' => $actor?->id,
            'email_hash' => hash('sha256', mb_strtolower((string) $account->email)),
            'policy' => $key,
            'version' => Policies::version($key),
            'context' => $context,
            'domain' => $domain,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 512) : null,
            'created_at' => $now,
        ], $policies);

        try {
            PolicyAcceptance::insert($rows);
        } catch (Throwable $e) {
            // Losing the evidence is bad; failing a signup over it is worse.
            // Loud in the logs so it is noticed.
            Log::error('policy acceptance not recorded', ['user' => $account->id, 'context' => $context, 'error' => $e->getMessage()]);
        }
    }

    /** @return Collection<int, PolicyAcceptance> */
    public function history(User $account, int $limit = 100): Collection
    {
        return PolicyAcceptance::with('actor:id,name')
            ->where('user_id', $account->id)
            ->latest('id')
            ->limit($limit)
            ->get();
    }
}
