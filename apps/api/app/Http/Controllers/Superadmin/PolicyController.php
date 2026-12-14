<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\PolicyAcceptance;
use App\Models\PolicyAnnouncement;
use App\Services\PolicyAnnouncer;
use App\Services\SecurityLog;
use App\Support\Policies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Policies in force, acceptance counts, and the "email everyone" button. */
class PolicyController extends Controller
{
    public function index(PolicyAnnouncer $announcer): JsonResponse
    {
        $accepted = PolicyAcceptance::query()
            ->selectRaw('policy, version, count(distinct user_id) as accounts')
            ->groupBy('policy', 'version')
            ->get();

        return response()->json([
            'policies' => collect(Policies::present())->map(fn ($p) => $p + [
                'accepted_accounts' => (int) ($accepted->first(fn ($r) => $r->policy === $p['key'] && $r->version === $p['version'])?->accounts ?? 0),
                'announced' => PolicyAnnouncement::where('policy', $p['key'])->where('version', $p['version'])->whereNotNull('sent_at')->exists(),
            ])->values(),
            'announcements' => PolicyAnnouncement::with('sender:id,email')->latest('id')->limit(50)->get()->map->present(),
            'recipient_count' => $announcer->recipientCount(),
        ]);
    }

    public function announce(Request $request, PolicyAnnouncer $announcer, SecurityLog $log): JsonResponse
    {
        // `policies` (several, one email) or the older single `policy`.
        $data = $request->validate([
            'policies' => ['required_without:policy', 'array', 'min:1'],
            'policies.*' => ['string', Rule::in(array_keys(Policies::all()))],
            'policy' => ['required_without:policies', Rule::in(array_keys(Policies::all()))],
            'summary' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $policies = array_values(array_unique($data['policies'] ?? [$data['policy']]));

        $result = $announcer->announce($policies, $data['summary'], $request->user());

        $log->record('admin.policy_announced', null, [
            'policies' => array_map(fn ($p) => ['policy' => $p, 'version' => Policies::version($p)], $policies),
            'queued' => $result['queued'],
        ]);

        return response()->json(['data' => [
            'announcement' => $result['announcement']->fresh('sender')->present(),
            'queued' => $result['queued'],
            'recipients' => $result['recipients'],
        ]]);
    }
}
