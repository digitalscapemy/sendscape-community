<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Models\BannedEmail;
use App\Models\User;
use App\Services\EmailBans;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The permanent signup ban list. Bans are usually written by the delete flow
 * (UserController::destroy); this is the list itself, a pre-emptive ban for
 * an address that never signed up, and unban.
 *
 * Only hashes are stored, so search is by EXACT address: the operator types
 * an email and we hash it the same way registration would.
 */
class BanController extends Controller
{
    use PerPage;

    public function __construct(protected EmailBans $bans) {}

    public function index(Request $request): JsonResponse
    {
        $bans = BannedEmail::query()
            ->with('bannedBy:id,name')
            ->when($request->filled('email'), fn ($q) => $q->where('email_hash', EmailBans::hash((string) $request->string('email'))))
            ->latest()
            ->latest('id')
            ->paginate($this->perPage($request, 25));

        return response()->json($bans->through(fn (BannedEmail $b) => $b->present()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        // A live account on this address is not deleted by a ban - that is the
        // delete flow's job. Refuse rather than leave a banned address that can
        // still sign in, which would look like the ban had failed.
        $owner = User::whereRaw('lower(email) = ?', [mb_strtolower($data['email'])])->first();

        if ($owner && ! $owner->isPurged()) {
            return response()->json([
                'error' => 'account_exists',
                'message' => 'An account uses this address. Delete it from the user page and tick "ban" instead.',
                'user_id' => $owner->id,
            ], 422);
        }

        $ban = $this->bans->ban($data['email'], $data['reason'] ?? null, $request->user());

        app(SecurityLog::class)->record('admin.email_banned', null, ['email' => $ban->email_hint, 'ban_id' => $ban->id]);

        return response()->json(['data' => $ban->load('bannedBy:id,name')->present()], 201);
    }

    public function destroy(BannedEmail $ban): JsonResponse
    {
        app(SecurityLog::class)->record('admin.email_unbanned', null, ['email' => $ban->email_hint, 'ban_id' => $ban->id]);

        $this->bans->unban($ban);

        return response()->json(['data' => true]);
    }
}
