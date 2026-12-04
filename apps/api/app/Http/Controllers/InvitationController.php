<?php

namespace App\Http\Controllers;

use App\Models\Invitation;
use Illuminate\Http\JsonResponse;

/**
 * Public preview of an invitation, so the accept page can render before the
 * invitee has signed in - or before they even have an account.
 *
 * It reveals the invited address to whoever holds the link, which is exactly
 * the person it was mailed to.
 */
class InvitationController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $invitation = Invitation::findByPlaintext($token);

        abort_unless($invitation, 404);

        $account = $invitation->account;

        return response()->json(['data' => [
            'email' => $invitation->email,
            'role' => $invitation->role,
            'expired' => $invitation->hasExpired(),
            'account' => $account && ! $account->isPurged() ? [
                'name' => $account->name,
                'id' => $account->id,
                'avatar' => $account->avatar,
            ] : null,
        ]]);
    }
}
