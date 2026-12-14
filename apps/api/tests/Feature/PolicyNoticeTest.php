<?php

namespace Tests\Feature;

use App\Mail\PoliciesUpdated;
use App\Models\Membership;
use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Services\PolicyAcceptances;
use App\Support\Policies;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Several policies announced as ONE email, which customers may turn off; the
 * dashboard notice tells every account that agreed to an older version, until
 * someone acknowledges it.
 */
class PolicyNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** An account that agreed to an OLDER version of these policies. */
    protected function oldAgreement(User $user, array $policies): void
    {
        foreach ($policies as $policy) {
            PolicyAcceptance::insert([
                'user_id' => $user->id,
                'policy' => $policy,
                'version' => '2026-01-01',
                'context' => 'register',
                'created_at' => now(),
            ]);
        }
    }

    public function test_several_policies_go_out_as_one_email_per_customer(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        $this->artisan('policy:announce', ['policies' => ['terms', 'aup', 'sending', 'enforcement'], '--summary' => 'Rate limits and a DPA.'])
            ->assertSuccessful();

        Mail::assertQueued(PoliciesUpdated::class, 2);
        Mail::assertQueued(PoliciesUpdated::class, fn ($m) => $m->hasTo($a->email) && count($m->policies) === 4);

        $vars = (new PoliciesUpdated($a, ['aup', 'terms'], 'x'))->templateVars();
        $this->assertStringContainsString('Acceptable Use Policy', $vars['policy_list']);
        $this->assertStringContainsString('Terms of Service', $vars['policy_list']);
        $this->assertStringContainsString('?topic=policy-updates', $vars['preferences_url']);

        // Every policy is marked announced for its version.
        $this->assertSame(4, \App\Models\PolicyAnnouncement::whereNotNull('sent_at')->count());

        // Re-running the same announcement mails nobody again.
        $this->artisan('policy:announce', ['policies' => ['enforcement', 'sending', 'aup', 'terms'], '--summary' => 'Rate limits and a DPA.'])
            ->assertSuccessful();
        Mail::assertQueued(PoliciesUpdated::class, 2);
        $this->assertNotNull($b->id);
    }

    public function test_customers_who_turned_policy_emails_off_are_not_mailed(): void
    {
        User::factory()->create();
        $off = User::factory()->create();
        $off->forceFill(['notify_policy_updates' => false])->save();

        $this->artisan('policy:announce', ['policies' => ['terms'], '--summary' => 'Something changed.'])->assertSuccessful();

        Mail::assertQueued(PoliciesUpdated::class, 1);
        Mail::assertNotQueued(PoliciesUpdated::class, fn ($m) => $m->hasTo($off->email));
    }

    public function test_the_email_link_turns_policy_emails_off(): void
    {
        $user = User::factory()->create();

        $this->getJson("/api/email-preferences/{$user->newsletter_unsubscribe_token}")
            ->assertOk()->assertJsonPath('data.policy_updates', true);
        $this->postJson("/api/email-preferences/{$user->newsletter_unsubscribe_token}/policy-updates")->assertOk();

        $this->assertFalse((bool) $user->fresh()->notify_policy_updates);
        // Product news is a separate preference and is left alone.
        $this->assertSame((bool) $user->notify_product_news, (bool) $user->fresh()->notify_product_news);
    }

    public function test_settings_can_toggle_policy_emails(): void
    {
        Sanctum::actingAs($user = User::factory()->create());

        $this->patchJson('/api/settings/notifications', ['key' => 'policy_updates', 'enabled' => false])
            ->assertOk()->assertJsonPath('data.notifications.policy_updates', false);
        $this->assertFalse((bool) $user->fresh()->notify_policy_updates);
    }

    public function test_the_dashboard_notice_shows_announced_changes_until_acknowledged(): void
    {
        $user = User::factory()->create();
        $this->oldAgreement($user, ['terms', 'aup']);
        Sanctum::actingAs($user);

        // Nothing announced yet: nothing to show.
        $this->getJson('/api/policy-notices')->assertOk()->assertJsonCount(0, 'data');

        $this->artisan('policy:announce', ['policies' => ['terms', 'aup', 'sending'], '--summary' => 'Rate limits and a DPA.'])->assertSuccessful();

        // Sending Rules were never agreed to by this account, so only two.
        $this->getJson('/api/policy-notices')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.summary', 'Rate limits and a DPA.');

        $this->postJson('/api/policy-notices/acknowledge')->assertOk()
            ->assertJsonPath('data.acknowledged', ['terms', 'aup']);

        $this->assertDatabaseHas('policy_acceptances', [
            'user_id' => $user->id, 'policy' => 'terms', 'version' => Policies::version('terms'), 'context' => 'notice',
        ]);
        $this->getJson('/api/policy-notices')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_an_account_that_agreed_to_the_current_version_sees_nothing(): void
    {
        $user = User::factory()->create();
        app(PolicyAcceptances::class)->record($user, $user, 'register');
        Sanctum::actingAs($user);

        $this->artisan('policy:announce', ['policies' => ['terms', 'aup'], '--summary' => 'Something changed.'])->assertSuccessful();

        $this->getJson('/api/policy-notices')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_superadmin_announces_several_policies_at_once(): void
    {
        User::factory()->create();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson('/api/superadmin/policies/announce', ['policies' => ['terms', 'aup'], 'summary' => 'Something changed.'])
            ->assertOk()->assertJsonPath('data.queued', 2);

        Mail::assertQueued(PoliciesUpdated::class, 2);
        $this->getJson('/api/superadmin/policies')->assertOk()
            ->assertJsonPath('policies.0.announced', true);
    }

    public function test_a_viewer_sees_the_notice_but_only_an_owner_or_admin_can_confirm_it(): void
    {
        $account = User::factory()->create();
        Membership::createOwner($account);
        $this->oldAgreement($account, ['terms']);
        $viewer = User::factory()->create();
        Membership::createOwner($viewer);
        $seat = new Membership;
        $seat->forceFill(['account_user_id' => $account->id, 'member_user_id' => $viewer->id, 'role' => Roles::VIEWER, 'status' => Membership::STATUS_ACTIVE, 'accepted_at' => now()])->save();

        $this->artisan('policy:announce', ['policies' => ['terms'], '--summary' => 'Something changed.'])->assertSuccessful();

        Sanctum::actingAs($viewer);
        $headers = ['X-Sendscape-Account' => (string) $account->id];
        $this->withHeaders($headers)->getJson('/api/policy-notices')->assertOk()->assertJsonCount(1, 'data');
        $this->withHeaders($headers)->postJson('/api/policy-notices/acknowledge')->assertForbidden();
        $this->assertDatabaseMissing('policy_acceptances', ['user_id' => $account->id, 'context' => 'notice']);
    }
}
