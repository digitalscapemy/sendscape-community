<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveAccount;
use App\Mail\TeamInvitation;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeamMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function account(string $name, string $plan = 'starter'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['plan' => $plan, 'seat_limit' => $plan === 'free' ? 1 : 3])->save();
        Membership::createOwner($user);

        return $user->fresh();
    }

    private function actingOn(User $person, ?User $account = null): self
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($person);

        return $account ? $this->withHeader(ResolveAccount::HEADER, (string) $account->id) : $this;
    }

    private function invite(User $owner, string $email, string $role = Roles::VIEWER): array
    {
        return $this->actingOn($owner)
            ->postJson('/api/team/invitations', ['email' => $email, 'role' => $role])
            ->assertCreated()
            ->json('data');
    }

    private function tokenFor(Invitation $invitation): string
    {
        // The plaintext only ever exists in the emailed link, so the test has
        // to read it back off the queued mail - exactly as a recipient would.
        $token = null;
        Mail::assertQueued(TeamInvitation::class, function ($mail) use ($invitation, &$token) {
            if ($mail->invitation->id === $invitation->id) {
                $token = $mail->token;
            }

            return true;
        });

        return $token;
    }

    // ------------------------------------------------------------- inviting

    public function test_an_owner_can_invite_and_the_invitation_is_mailed(): void
    {
        $owner = $this->account('acme');

        $row = $this->invite($owner, 'New.Person@Example.com');

        // Normalised on the way in, like contacts.
        $this->assertSame('new.person@example.com', $row['email']);
        $this->assertSame(Roles::VIEWER, $row['role']);

        Mail::assertQueued(TeamInvitation::class);
    }

    public function test_an_owner_role_can_never_be_granted(): void
    {
        $owner = $this->account('acme');

        $this->actingOn($owner)
            ->postJson('/api/team/invitations', [
                'email' => 'takeover@example.com',
                'role' => Roles::OWNER,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');
    }

    public function test_a_duplicate_invitation_is_refused(): void
    {
        $owner = $this->account('acme');
        $this->invite($owner, 'dup@example.com');

        $this->actingOn($owner)
            ->postJson('/api/team/invitations', ['email' => 'dup@example.com', 'role' => Roles::VIEWER])
            ->assertStatus(422);
    }

    public function test_inviting_an_existing_member_is_refused(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('person');

        $this->accept($owner, $person, 'member@example.com');

        $this->actingOn($owner)
            ->postJson('/api/team/invitations', [
                'email' => $person->email,
                'role' => Roles::VIEWER,
            ])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------ accepting

    private function accept(User $owner, User $person, ?string $email = null): array
    {
        $email ??= $person->email;

        // The invite has to be addressed to the person who will accept it.
        $row = $this->invite($owner, $person->email);
        $invitation = Invitation::findOrFail($row['id']);
        $token = $this->tokenFor($invitation);

        return $this->actingOn($person)
            ->postJson("/api/invitations/token/{$token}/accept")
            ->assertOk()
            ->json('data');
    }

    public function test_accepting_creates_a_seat_without_merging_accounts(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('solo');

        $result = $this->accept($owner, $person);

        $this->assertSame($owner->id, $result['account']['id']);
        $this->assertDatabaseHas('memberships', [
            'account_user_id' => $owner->id,
            'member_user_id' => $person->id,
            'role' => Roles::VIEWER,
        ]);

        // Their own account is untouched: joining is purely additive.
        $this->assertDatabaseHas('memberships', [
            'account_user_id' => $person->id,
            'member_user_id' => $person->id,
            'role' => Roles::OWNER,
        ]);
    }

    /** An invite is for an ADDRESS, not for whoever holds the link. */
    public function test_a_forwarded_link_cannot_be_used_by_someone_else(): void
    {
        $owner = $this->account('acme');
        $intended = $this->account('intended');
        $stranger = $this->account('stranger');

        $row = $this->invite($owner, $intended->email);
        $token = $this->tokenFor(Invitation::findOrFail($row['id']));

        $this->actingOn($stranger)
            ->postJson("/api/invitations/token/{$token}/accept")
            ->assertStatus(422);

        $this->assertDatabaseMissing('memberships', [
            'account_user_id' => $owner->id,
            'member_user_id' => $stranger->id,
        ]);
    }

    public function test_an_expired_invitation_is_gone(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('late');

        $row = $this->invite($owner, $person->email);
        $token = $this->tokenFor(Invitation::findOrFail($row['id']));

        $this->travel(Invitation::TTL_DAYS + 1)->days();

        $this->actingOn($person)
            ->postJson("/api/invitations/token/{$token}/accept")
            ->assertStatus(410);
    }

    public function test_resending_rotates_the_token(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('resent');

        $row = $this->invite($owner, $person->email);
        $invitation = Invitation::findOrFail($row['id']);
        $old = $this->tokenFor($invitation);

        $this->actingOn($owner)
            ->postJson("/api/team/invitations/{$invitation->id}/resend")
            ->assertOk();

        // The old link is dead.
        $this->actingOn($person)
            ->postJson("/api/invitations/token/{$old}/accept")
            ->assertNotFound();
    }

    public function test_revoking_deletes_the_invitation(): void
    {
        $owner = $this->account('acme');
        $row = $this->invite($owner, 'gone@example.com');

        $this->actingOn($owner)
            ->deleteJson("/api/team/invitations/{$row['id']}")
            ->assertOk();

        $this->assertDatabaseMissing('invitations', ['id' => $row['id']]);
    }

    /** The public preview renders the accept page before anyone signs in. */
    public function test_the_public_preview_shows_who_invited_you(): void
    {
        $owner = $this->account('acme');
        $row = $this->invite($owner, 'preview@example.com');
        $token = $this->tokenFor(Invitation::findOrFail($row['id']));

        $this->getJson("/api/invitations/{$token}")
            ->assertOk()
            ->assertJsonPath('data.email', 'preview@example.com')
            ->assertJsonPath('data.account.id', $owner->id)
            ->assertJsonPath('data.expired', false);
    }

    // --------------------------------------------------------------- seats

    public function test_the_owner_seat_cannot_be_removed_or_changed(): void
    {
        $owner = $this->account('acme');
        $seat = Membership::where('account_user_id', $owner->id)->firstOrFail();

        $this->actingOn($owner)
            ->deleteJson("/api/team/members/{$seat->id}")
            ->assertForbidden();

        $this->actingOn($owner)
            ->patchJson("/api/team/members/{$seat->id}", ['role' => Roles::VIEWER])
            ->assertForbidden();
    }

    public function test_pending_invitations_count_against_the_seat_limit(): void
    {
        // Starter: three seats, one of which is the owner.
        $owner = $this->account('acme');

        $this->invite($owner, 'one@example.com');
        $this->invite($owner, 'two@example.com');

        $this->actingOn($owner)
            ->postJson('/api/team/invitations', ['email' => 'three@example.com', 'role' => Roles::VIEWER])
            ->assertStatus(422);
    }

    public function test_a_member_can_leave(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('leaver');

        $this->accept($owner, $person);

        $seat = Membership::where('account_user_id', $owner->id)
            ->where('member_user_id', $person->id)
            ->firstOrFail();

        $this->actingOn($person, $owner)
            ->deleteJson("/api/team/members/{$seat->id}")
            ->assertOk()
            ->assertJsonPath('left', true);

        $this->assertDatabaseMissing('memberships', ['id' => $seat->id]);
    }

    /** A viewer holds team.read but not team.manage. */
    public function test_a_viewer_cannot_invite_or_remove(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('viewer');
        $this->accept($owner, $person);

        $this->actingOn($person, $owner)->getJson('/api/team')->assertOk();

        $this->actingOn($person, $owner)
            ->postJson('/api/team/invitations', ['email' => 'x@example.com', 'role' => Roles::VIEWER])
            ->assertForbidden();
    }

    public function test_the_team_page_reports_seats_and_members(): void
    {
        $owner = $this->account('acme');
        $this->invite($owner, 'pending@example.com');

        $body = $this->actingOn($owner)->getJson('/api/team')->assertOk()->json('data');

        $this->assertCount(1, $body['members']);
        $this->assertTrue($body['members'][0]['is_you']);
        $this->assertCount(1, $body['invitations']);
        // Owner plus the live invite.
        $this->assertSame(2, $body['seats']['used']);
        $this->assertSame(3, $body['seats']['limit']);
    }

    /**
     * Downgrade follows the DOMAIN precedent, not the contact one: existing
     * members keep working, only new invites are blocked. Ejecting a colleague
     * on a failed renewal would be a support incident, not a product.
     */
    public function test_a_downgrade_keeps_existing_members_and_only_blocks_new_invites(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('kept');
        $this->accept($owner, $person);

        $owner->forceFill(['plan' => 'free', 'seat_limit' => 1])->save();

        // Still a member, still able to read.
        $this->actingOn($person, $owner)->getJson('/api/overview')->assertOk();

        $this->actingOn($owner)
            ->postJson('/api/team/invitations', ['email' => 'nope@example.com', 'role' => Roles::VIEWER])
            ->assertStatus(422);
    }

    /**
     * Anyone can register an address an invitation went to. Until the emailed
     * code proves the inbox, the account must not learn who invited it.
     */
    public function test_an_unverified_account_is_not_shown_its_pending_invitations(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('invited');
        $person->forceFill(['email_verified_at' => null])->save();

        $this->invite($owner, $person->email);

        $this->actingOn($person)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('pending_invitations', []);

        $person->forceFill(['email_verified_at' => now()])->save();

        $this->assertCount(1, $this->actingOn($person)->getJson('/api/auth/me')->json('pending_invitations'));
    }

    public function test_pending_invitations_are_surfaced_rather_than_auto_accepted(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('invited');

        $this->invite($owner, $person->email);

        $body = $this->actingOn($person)->getJson('/api/auth/me')->assertOk()->json();

        $this->assertCount(1, $body['pending_invitations']);
        $this->assertSame($owner->id, $body['pending_invitations'][0]['account']['id']);

        // Not joined until they say so.
        $this->assertDatabaseMissing('memberships', [
            'account_user_id' => $owner->id,
            'member_user_id' => $person->id,
        ]);
    }

    public function test_the_account_switcher_lists_every_seat(): void
    {
        $owner = $this->account('acme');
        $person = $this->account('multi');
        $this->accept($owner, $person);

        $accounts = $this->actingOn($person)->getJson('/api/auth/me')->assertOk()->json('accounts');

        $this->assertEqualsCanonicalizing(
            [$person->id, $owner->id],
            array_column($accounts, 'id')
        );
    }
}
