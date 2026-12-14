<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveAccount;
use App\Models\AccountRestriction;
use App\Models\ApiKey;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\ContactSegment;
use App\Models\Domain;
use App\Models\InboundEmail;
use App\Models\Membership;
use App\Models\SendLog;
use App\Models\SmtpCredential;
use App\Models\Suppression;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\AccountPurger;
use App\Services\PolicyAcceptances;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * THE test for the team feature.
 *
 * Every account-scoped controller had its tenant lookup swapped from
 * $request->user() to $request->account(). A single missed call site would
 * silently keep resolving to the signed-in person instead - which for a member
 * acting on someone else's account means showing them their OWN data under
 * that account's name, and for a solo user means no change at all, so nothing
 * would look broken.
 *
 * This seeds identical entities in two accounts and checks both directions:
 * with a header (does it read A's data?) and without one (does it fall back to
 * the person's own?).
 */
class AccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->owner = $this->accountWithData('alpha', 'alpha.test');
        $this->other = $this->accountWithData('beta', 'beta.test');

        // A person with their own account, who is also a viewer on alpha.
        $this->member = $this->accountWithData('gamma', 'gamma.test');

        $seat = new Membership;
        $seat->forceFill([
            'account_user_id' => $this->owner->id,
            'member_user_id' => $this->member->id,
            'role' => Roles::VIEWER,
            'status' => Membership::STATUS_ACTIVE,
            'accepted_at' => now(),
        ])->save();
    }

    private function accountWithData(string $name, string $domain): User
    {
        $user = User::factory()->create(['name' => $name]);
        Membership::createOwner($user);

        $domainRow = Domain::create([
            'user_id' => $user->id,
            'domain' => $domain,
            'verification_status' => 'verified',
            'dkim_status' => 'success',
        ]);

        InboundEmail::create([
            'user_id' => $user->id,
            'domain_id' => $domainRow->id,
            'domain' => $domain,
            'ses_message_id' => "ses-{$name}",
            'status' => 'received',
            'from_address' => 'someone@outside.test',
            'to' => ["hello@{$domain}"],
            'recipients' => ["hello@{$domain}"],
            'subject' => "{$name} inbound",
            'received_at' => now(),
        ]);

        ApiKey::mint($user, "{$name} key");
        SmtpCredential::mint($user, "{$name} smtp");

        SendLog::create([
            'user_id' => $user->id,
            'from_address' => "hi@{$domain}",
            'to_address' => "dest@{$domain}",
            'subject' => "{$name} subject",
            'channel' => 'api',
            'status' => 'accepted',
        ]);

        Suppression::create([
            'user_id' => $user->id,
            'address' => "bounced@{$domain}",
            'reason' => 'bounce',
        ]);

        Contact::create(['user_id' => $user->id, 'email' => "contact@{$domain}"]);
        ContactGroup::create(['user_id' => $user->id, 'name' => "{$name} group"]);
        ContactSegment::create(['user_id' => $user->id, 'name' => "{$name} segment", 'rules' => ['match' => 'all', 'conditions' => [['field' => 'email', 'op' => 'ends_with', 'value' => $domain]]]]);
        WebhookEndpoint::mint($user, "https://hooks.{$domain}/sendscape", ['email.sent']);
        $user->automations()->create(['name' => "{$name} automation"])
            ->saveGraph(['steps' => [['key' => 'start', 'type' => 'trigger', 'config' => ['event_name' => "{$name}.event"]]], 'connections' => []]);
        $user->eventDefinitions()->create(['name' => "{$name}.event"]);

        return $user->fresh();
    }

    /** The header carries the account's numeric user id; a raw string is sent as-is. */
    private function asAccount(User $person, User|string|null $account = null): self
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($person);

        if ($account === null) {
            return $this;
        }

        return $this->withHeader(
            ResolveAccount::HEADER,
            $account instanceof User ? (string) $account->id : $account
        );
    }

    // -------------------------------------------------------- own account

    /**
     * With no header at all, every endpoint must resolve to the caller's own
     * account. This is what catches a controller that was missed in the sweep
     * and silently kept using $request->user().
     */
    public function test_without_a_header_a_user_sees_only_their_own_data(): void
    {
        $body = $this->asAccount($this->owner)->getJson('/api/domains')->assertOk()->json('data');
        $this->assertSame(['alpha.test'], array_column($body, 'domain'));

        $this->assertSame(
            ['alpha key'],
            array_column($this->asAccount($this->owner)->getJson('/api/api-keys')->json('data'), 'name')
        );

        $this->assertSame(
            ['alpha subject'],
            array_column($this->asAccount($this->owner)->getJson('/api/send-logs')->json('data'), 'subject')
        );

        $this->assertSame(
            ['bounced@alpha.test'],
            array_column($this->asAccount($this->owner)->getJson('/api/suppressions')->json('data'), 'address')
        );

        $this->assertSame(
            ['contact@alpha.test'],
            array_column($this->asAccount($this->owner)->getJson('/api/contacts')->json('data'), 'email')
        );

        $this->assertSame(
            ['alpha group'],
            array_column($this->asAccount($this->owner)->getJson('/api/contact-groups')->json('data'), 'name')
        );

        $this->assertSame(
            ['https://hooks.alpha.test/sendscape'],
            array_column($this->asAccount($this->owner)->getJson('/api/webhooks')->json('data'), 'url')
        );

        $this->assertSame(
            ['alpha inbound'],
            array_column($this->asAccount($this->owner)->getJson('/api/received-emails')->json('data'), 'subject')
        );
        $foreign = InboundEmail::where('user_id', '!=', $this->owner->id)->value('id');
        $this->asAccount($this->owner)->getJson("/api/received-emails/{$foreign}")->assertNotFound();

        $this->assertSame(
            ['alpha automation'],
            array_column($this->asAccount($this->owner)->getJson('/api/automations')->json('data'), 'name')
        );
        $this->assertSame(
            ['alpha.event'],
            array_column($this->asAccount($this->owner)->getJson('/api/events')->json('data'), 'name')
        );

        $segments = $this->asAccount($this->owner)->getJson('/api/segments')->assertOk()->json('data');
        $this->assertSame(['alpha segment'], array_column($segments, 'name'));
        $this->assertSame([1], array_column($segments, 'contacts_count'), 'the rule matched only alpha\'s own contact');
        // Sending controls (custom limit) read the acting account, never another one.
        $this->other->forceFill(['custom_monthly_limit' => 7])->save();
        $controls = $this->asAccount($this->owner)->getJson('/api/sending-controls')->assertOk()->json('data');
        $this->assertNull($controls['custom_limit']['limit']);
        $foreignLog = \App\Models\SendLog::where('user_id', '!=', $this->owner->id)->value('id');
        if ($foreignLog) {
            $this->asAccount($this->owner)->getJson("/api/send-logs/{$foreignLog}/insights")->assertNotFound();
        }
    }

    /**
     * Health, restrictions, appeals and policy acceptances follow the acting
     * account like every other surface - including in limited mode.
     */
    public function test_trust_and_safety_surfaces_follow_the_acting_account(): void
    {
        foreach ([$this->owner, $this->other] as $u) {
            $u->forceFill(User::pauseAttributes("{$u->name} paused", 'manual'))->save();
            app(PolicyAcceptances::class)->record($u, $u, 'domain_add', null, "{$u->name}.test");
        }
        $alphaRestriction = AccountRestriction::where('user_id', $this->owner->id)->sole();
        $betaRestriction = AccountRestriction::where('user_id', $this->other->id)->sole();

        $this->asAccount($this->owner)->getJson('/api/health')->assertOk()
            ->assertJsonPath('data.restriction.id', $alphaRestriction->id);
        $this->assertSame([$alphaRestriction->id], array_column($this->asAccount($this->owner)->getJson('/api/health/restrictions')->json('data'), 'id'));
        $this->assertSame(['alpha.test'], array_values(array_unique(array_column($this->asAccount($this->owner)->getJson('/api/policy-acceptances')->json('data'), 'domain'))));

        // A member reading alpha sees alpha, never their own or beta's.
        $this->assertSame([$alphaRestriction->id], array_column($this->asAccount($this->member, $this->owner)->getJson('/api/health/restrictions')->json('data'), 'id'));

        // Nobody can appeal another account's restriction.
        $this->asAccount($this->owner)->postJson('/api/appeals', [
            'restriction_id' => $betaRestriction->id,
            'cause' => str_repeat('We cleaned our list and use double opt-in. ', 2),
            'remediation' => ['removed_bounced'],
            'accept_policy' => true,
        ])->assertNotFound();
    }

    // ----------------------------------------------------- acting as another

    public function test_a_member_reads_the_accounts_data_not_their_own(): void
    {
        // gamma is a viewer on alpha. Reading alpha must show ALPHA's rows.
        $domains = $this->asAccount($this->member, $this->owner)
            ->getJson('/api/domains')->assertOk()->json('data');

        $this->assertSame(['alpha.test'], array_column($domains, 'domain'));

        $logs = $this->asAccount($this->member, $this->owner)
            ->getJson('/api/send-logs')->assertOk()->json('data');

        $this->assertSame(['alpha subject'], array_column($logs, 'subject'));
    }

    public function test_dropping_the_header_puts_a_member_back_on_their_own_account(): void
    {
        $domains = $this->asAccount($this->member)->getJson('/api/domains')->assertOk()->json('data');

        $this->assertSame(['gamma.test'], array_column($domains, 'domain'));
    }

    /** A forged header buys nothing: membership is re-checked per request. */
    public function test_a_header_for_an_account_you_do_not_belong_to_is_refused(): void
    {
        $this->asAccount($this->member, $this->other)
            ->getJson('/api/domains')
            ->assertForbidden()
            ->assertJsonPath('error', 'account_forbidden');
    }

    public function test_a_header_for_an_unknown_account_is_refused(): void
    {
        $this->asAccount($this->owner, '999999')
            ->getJson('/api/domains')
            ->assertForbidden();
    }

    /**
     * The header used to carry a username. A stale client still sending one
     * (or any non-numeric value) resolves to no account and is refused on a
     * strict route rather than silently falling back to the caller's own.
     */
    public function test_a_non_numeric_header_such_as_an_old_username_is_refused(): void
    {
        $this->asAccount($this->member, 'alpha')
            ->getJson('/api/domains')
            ->assertForbidden()
            ->assertJsonPath('error', 'account_forbidden');
    }

    /** Removing a member takes effect on their next call - no token surgery. */
    public function test_revoking_a_seat_takes_effect_immediately(): void
    {
        $this->asAccount($this->member, $this->owner)->getJson('/api/domains')->assertOk();

        Membership::where('account_user_id', $this->owner->id)
            ->where('member_user_id', $this->member->id)
            ->delete();

        $this->asAccount($this->member, $this->owner)->getJson('/api/domains')->assertForbidden();
    }

    /**
     * /auth/me is lenient on purpose: it is how the SPA learns which accounts
     * it may use, so a revoked selection must still get an answer.
     */
    public function test_auth_me_answers_even_for_a_revoked_selection(): void
    {
        Membership::where('account_user_id', $this->owner->id)
            ->where('member_user_id', $this->member->id)
            ->delete();

        $this->asAccount($this->member, $this->owner)
            ->getJson('/api/auth/me')
            ->assertOk()
            // Fell back to their own account.
            ->assertJsonPath('account.id', $this->member->id);
    }

    // ------------------------------------------------------------ abilities

    public function test_a_viewer_cannot_write_or_read_privileged_surfaces(): void
    {
        // Contacts are excluded from viewer on purpose - it is what makes the
        // role safe to hand to an outside contractor.
        $this->asAccount($this->member, $this->owner)->getJson('/api/contacts')->assertForbidden();
        $this->asAccount($this->member, $this->owner)->getJson('/api/contacts/property-keys')->assertForbidden();
        $this->asAccount($this->member, $this->owner)->getJson('/api/segments')->assertForbidden();
        $this->asAccount($this->member, $this->owner)->postJson('/api/segments/count', ['rules' => []])->assertForbidden();
        $this->asAccount($this->member, $this->owner)->getJson('/api/api-keys')->assertForbidden();
        $this->asAccount($this->member, $this->owner)->getJson('/api/smtp-credentials')->assertForbidden();
        $this->asAccount($this->member, $this->owner)->getJson('/api/webhooks')->assertForbidden();
        // Received mail is other people's content - not for a viewer.
        $this->asAccount($this->member, $this->owner)->getJson('/api/received-emails')->assertForbidden();
        $domainId = $this->owner->domains()->value('id');
        $this->asAccount($this->member, $this->owner)
            ->patchJson("/api/domains/{$domainId}/inbound", ['enabled' => true])
            ->assertForbidden();
        $this->asAccount($this->member, $this->owner)
            ->postJson('/api/webhooks', ['url' => 'https://hooks.example.com/x', 'events' => ['email.sent']])
            ->assertForbidden();

        $this->asAccount($this->member, $this->owner)
            ->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'sneaky.test'])
            ->assertForbidden();

        $this->asAccount($this->member, $this->owner)
            ->postJson('/api/api-keys', ['name' => 'Sneaky'])
            ->assertForbidden();
    }

    /** The exports follow the acting account; the import is a write a viewer lacks. */
    public function test_exports_and_imports_follow_the_acting_account(): void
    {
        $csv = $this->asAccount($this->member, $this->owner)->get('/api/send-logs/export.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('alpha subject', $csv);
        $this->assertStringNotContainsString('beta subject', $csv);
        $this->assertStringNotContainsString('gamma subject', $csv);

        $csv = $this->asAccount($this->member, $this->owner)->get('/api/suppressions/export.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('bounced@alpha.test', $csv);
        $this->assertStringNotContainsString('bounced@gamma.test', $csv);

        $this->asAccount($this->member, $this->owner)
            ->postJson('/api/suppressions/import', ['addresses' => ['x@sneaky.test']])
            ->assertForbidden();
    }

    public function test_deleting_your_account_never_touches_the_one_you_are_a_guest_on(): void
    {
        $this->asAccount($this->member, $this->owner)
            ->deleteJson('/api/settings/account', ['confirmation' => 'wrong@example.com'])
            ->assertStatus(422);

        // alpha is untouched either way.
        $this->assertDatabaseHas('users', ['id' => $this->owner->id, 'purged_at' => null]);
    }

    // ------------------------------------------------------------- lifecycle

    public function test_purging_an_account_removes_every_seat_on_it(): void
    {
        $this->assertSame(2, Membership::where('account_user_id', $this->owner->id)->count());

        app(AccountPurger::class)->purge($this->owner->fresh());

        $this->assertSame(0, Membership::where('account_user_id', $this->owner->id)->count());
        $this->assertSame(0, Membership::where('member_user_id', $this->owner->id)->count());
    }
}
