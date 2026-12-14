<?php

namespace App\Services;

use App\Models\PolicyAcceptance;
use App\Models\PolicyAnnouncement;
use App\Models\User;
use App\Support\Policies;
use Illuminate\Http\Request;

/**
 * The dashboard half of a policy announcement.
 *
 * Once a new version of a policy has been announced, every account that had
 * agreed to an EARLIER version of it sees a notice in the dashboard until a
 * member acknowledges it. That is what makes the policy email optional: an
 * account that turned the email off still learns of the change, and the
 * acknowledgement is recorded like any other agreement (policy_acceptances,
 * context "notice": version, person, IP, browser).
 *
 * Policies the account never agreed to (a new user who has not added a
 * domain yet has not agreed to the sending rules) are not shown - they are
 * agreed to at their own checkpoint, at the current version.
 */
class PolicyNotices
{
    public function __construct(protected PolicyAcceptances $acceptances) {}

    /** @return list<array{key: string, name: string, version: string, path: string, url: string, summary: string|null}> */
    public function pending(User $account): array
    {
        $agreed = PolicyAcceptance::query()
            ->where('user_id', $account->id)
            ->get(['policy', 'version'])
            ->groupBy('policy')
            ->map(fn ($rows) => $rows->pluck('version')->all());

        $out = [];
        foreach (Policies::present() as $p) {
            $versions = $agreed->get($p['key'], []);
            if ($versions === [] || in_array($p['version'], $versions, true)) {
                continue;
            }

            $announcement = PolicyAnnouncement::where('policy', $p['key'])
                ->where('version', $p['version'])
                ->whereNotNull('sent_at')
                ->first();
            if (! $announcement) {
                continue; // not announced yet: nothing to tell
            }

            $out[] = [
                'key' => $p['key'],
                'name' => $p['name'],
                'version' => $p['version'],
                'path' => $p['path'],
                'url' => $p['url'],
                'summary' => $announcement->summary,
            ];
        }

        return $out;
    }

    /** @return list<string> the policy keys acknowledged */
    public function acknowledge(User $account, User $actor, ?Request $request = null): array
    {
        $keys = array_column($this->pending($account), 'key');
        if ($keys !== []) {
            $this->acceptances->record($account, $actor, 'notice', $request, null, $keys);
        }

        return $keys;
    }
}
