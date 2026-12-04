<?php

namespace App\Http\Controllers;

use App\Mail\TeamInvitation;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Services\PlatformMailer;
use App\Services\SecurityLog;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Team membership: who may act as this account, and who has been asked to.
 *
 * The account itself is a User row, so nothing here repoints a tenant - a seat
 * is only a grant of access to an existing one.
 */
class TeamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $account = $request->account();

        $members = $account->accountMemberships()
            ->with('member:id,name,email,avatar')
            ->get()
            ->map(function (Membership $m) use ($request) {
                $row = $m->present();
                $row['is_you'] = $m->member_user_id === $request->user()->id;

                return $row;
            })
            ->values();

        $invitations = Invitation::where('account_user_id', $account->id)
            ->latest()
            ->get()
            ->map(fn (Invitation $i) => $i->present())
            ->values();

        return response()->json(['data' => [
            'members' => $members,
            'invitations' => $invitations,
            'seats' => [
                // Pending invites count: five outstanding invites must not be
                // able to overfill three seats.
                'used' => $this->seatsUsed($account),
                'limit' => $account->seat_limit,
            ],
            'assignable_roles' => Roles::ASSIGNABLE,
        ]]);
    }

    public function invite(Request $request): JsonResponse
    {
        $account = $request->account();
        $actorRole = $request->membership()?->role ?? Roles::OWNER;

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            // OWNER is absent from ASSIGNABLE by construction: there is exactly
            // one owner and it is the account itself.
            'role' => ['required', Rule::in(Roles::ASSIGNABLE)],
        ]);

        // An admin may grant at most admin. Nobody may grant above their rank.
        abort_unless(Roles::atLeast($actorRole, $data['role']), 403, 'You cannot grant that role.');

        $email = Invitation::normalizeEmail($data['email']);

        abort_if(
            $this->seatsUsed($account) >= $account->seat_limit,
            422,
            'This account has no seats left. Remove a member or upgrade to invite someone new.'
        );

        $existing = User::where('email', $email)->first();

        abort_if(
            $existing && $account->accountMemberships()->where('member_user_id', $existing->id)->exists(),
            422,
            'That person is already on this account.'
        );

        // One live invite per address per account - the row is deleted on
        // accept, revoke and decline, so this is a plain unique index.
        abort_if(
            Invitation::where('account_user_id', $account->id)->where('email', $email)->exists(),
            422,
            'There is already a pending invitation for that address.'
        );

        [$invitation, $token] = Invitation::mint($account, $email, $data['role'], $request->user());

        $this->deliver($invitation, $token, $request->user());

        app(SecurityLog::class)->record('team.invited', $account, [
            'email' => $email,
            'role' => $data['role'],
        ]);

        return response()->json(['data' => $invitation->present()], 201);
    }

    public function resend(Request $request, Invitation $invitation): JsonResponse
    {
        $this->authorizeInvitation($request, $invitation);

        $token = $invitation->rotate();
        $this->deliver($invitation->fresh(), $token, $request->user());

        return response()->json(['data' => $invitation->fresh()->present()]);
    }

    public function revokeInvitation(Request $request, Invitation $invitation): JsonResponse
    {
        $this->authorizeInvitation($request, $invitation);

        $email = $invitation->email;
        $invitation->delete();

        app(SecurityLog::class)->record('team.invitation_revoked', $request->account(), [
            'email' => $email,
        ]);

        return response()->json(['data' => true]);
    }

    public function updateMember(Request $request, Membership $membership): JsonResponse
    {
        $account = $request->account();
        $actorRole = $request->membership()?->role ?? Roles::OWNER;

        abort_unless($membership->account_user_id === $account->id, 404);
        // The owner seat is immortal while the account lives.
        abort_if($membership->isOwner(), 403, 'The owner cannot be changed.');
        abort_if(
            $membership->member_user_id === $request->user()->id,
            403,
            'You cannot change your own role.'
        );
        abort_unless(Roles::atLeast($actorRole, $membership->role), 403, 'You cannot change that member.');

        $data = $request->validate(['role' => ['required', Rule::in(Roles::ASSIGNABLE)]]);

        abort_unless(Roles::atLeast($actorRole, $data['role']), 403, 'You cannot grant that role.');

        $membership->forceFill(['role' => $data['role']])->save();

        app(SecurityLog::class)->record('team.role_changed', $account, [
            'member_id' => $membership->member_user_id,
            'role' => $data['role'],
        ]);

        return response()->json(['data' => $membership->fresh()->load('member:id,name,email,avatar')->present()]);
    }

    public function removeMember(Request $request, Membership $membership): JsonResponse
    {
        $account = $request->account();

        abort_unless($membership->account_user_id === $account->id, 404);
        abort_if($membership->isOwner(), 403, 'The owner cannot be removed.');

        // Leaving is always allowed; removing someone else needs team.manage.
        $leaving = $membership->member_user_id === $request->user()->id;
        abort_unless($leaving || $request->allows('team.manage'), 403, 'Your role does not allow that.');

        if (! $leaving) {
            $actorRole = $request->membership()?->role ?? Roles::OWNER;
            abort_unless(Roles::atLeast($actorRole, $membership->role), 403, 'You cannot remove that member.');
        }

        $memberId = $membership->member_user_id;
        $membership->delete();

        app(SecurityLog::class)->record(
            $leaving ? 'team.left' : 'team.member_removed',
            $account,
            ['member_id' => $memberId]
        );

        return response()->json(['data' => true, 'left' => $leaving]);
    }

    /** The emailed link. Public preview lives in InvitationController. */
    public function acceptByToken(Request $request, string $token): JsonResponse
    {
        $invitation = Invitation::findByPlaintext($token);

        abort_unless($invitation, 404);

        return response()->json(['data' => $this->accept($invitation, $request->user())]);
    }

    /** The in-app banner path, for an invitation already visible to this user. */
    public function acceptById(Request $request, Invitation $invitation): JsonResponse
    {
        abort_unless(
            strcasecmp($invitation->email, $request->user()->email) === 0,
            403
        );

        return response()->json(['data' => $this->accept($invitation, $request->user())]);
    }

    public function decline(Request $request, Invitation $invitation): JsonResponse
    {
        abort_unless(strcasecmp($invitation->email, $request->user()->email) === 0, 403);

        $invitation->delete();

        return response()->json(['data' => true]);
    }

    /**
     * Turn an invitation into a seat.
     *
     * Never merges accounts: being a member of another account is purely
     * additive, and the invitee's own account keeps working exactly as before.
     */
    protected function accept(Invitation $invitation, User $person): array
    {
        abort_if($invitation->hasExpired(), 410, 'This invitation has expired. Ask for a new one.');

        // An invite is for an ADDRESS, not for whoever holds the link - which
        // is also why an invited email that registers normally is never
        // auto-accepted.
        abort_if(
            strcasecmp($invitation->email, $person->email) !== 0,
            422,
            "This invitation is for {$invitation->email}. Sign in with that address to accept it."
        );

        $account = $invitation->account;
        abort_unless($account && ! $account->isPurged(), 410, 'That account no longer exists.');

        return DB::transaction(function () use ($invitation, $person, $account) {
            // Re-checked under a lock: two pending invites can be accepted a
            // minute apart into one remaining seat. The lock is on the
            // ACCOUNT's users row, not on the memberships: Postgres refuses
            // FOR UPDATE on an aggregate ("not allowed with aggregate
            // functions"), and SQLite drops the clause, so the suite can't
            // see that failure.
            User::whereKey($account->id)->lockForUpdate()->first();

            $used = Membership::where('account_user_id', $account->id)
                ->where('status', Membership::STATUS_ACTIVE)
                ->count();

            abort_if(
                $used >= $account->seat_limit,
                409,
                'This account has no seats left. Ask the owner to upgrade.'
            );

            $membership = new Membership;
            $membership->forceFill([
                'account_user_id' => $account->id,
                'member_user_id' => $person->id,
                'role' => $invitation->role,
                'status' => Membership::STATUS_ACTIVE,
                'invited_by_id' => $invitation->invited_by_id,
                'accepted_at' => now(),
            ])->save();

            // The membership row IS the record now.
            $invitation->delete();

            app(SecurityLog::class)->record('team.joined', $account, [
                'member_id' => $person->id,
                'role' => $membership->role,
            ], $person);

            return [
                'account' => [
                    'id' => $account->id,
                    'name' => $account->name,
                ],
                'role' => $membership->role,
            ];
        });
    }

    /** Active seats plus live invitations. */
    protected function seatsUsed(User $account): int
    {
        return $account->accountMemberships()->where('status', Membership::STATUS_ACTIVE)->count()
            + Invitation::where('account_user_id', $account->id)->where('expires_at', '>', now())->count();
    }

    protected function authorizeInvitation(Request $request, Invitation $invitation): void
    {
        abort_unless($invitation->account_user_id === $request->account()->id, 404);
    }

    protected function deliver(Invitation $invitation, string $token, User $inviter): void
    {
        // Addressed to an email, not a User: the invitee may not have an
        // account yet, so there is no preference to check. Still routed
        // through PlatformMailer, which owns the facade and swallows a send
        // failure - an SES hiccup must never lose the invitation row, because
        // the invite can always be resent.
        app(PlatformMailer::class)->sendToAddress(
            $invitation->email,
            new TeamInvitation($invitation, $inviter, $token)
        );
    }
}
