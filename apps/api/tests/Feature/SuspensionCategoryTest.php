<?php

namespace Tests\Feature;

use App\Models\AccountRestriction;
use App\Models\BlockedDomain;
use App\Models\Domain;
use App\Models\User;
use App\Services\DomainBlocklist;
use App\Services\SesClient;
use App\Services\SuspendedDomainRelease;
use App\Support\SuspensionCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A suspension carries a category (App\Support\SuspensionCategories): it is
 * stored on the user and the restriction row, drives what the customer is
 * told, and decides whether released domains are blocklisted.
 */
class SuspensionCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function suspendAsOperator(User $user, array $body)
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        return $this->postJson("/api/superadmin/users/{$user->id}/suspend", $body);
    }

    public function test_an_operator_suspension_records_its_category_everywhere(): void
    {
        $user = User::factory()->create();

        $this->suspendAsOperator($user, ['reason' => 'Fake bank login page.', 'category' => 'phishing'])
            ->assertOk()
            ->assertJsonPath('data.suspended_source', 'phishing');

        $user = $user->fresh();
        $this->assertSame('phishing', $user->suspended_source);
        $this->assertArrayHasKey('by', $user->suspended_details);

        $r = AccountRestriction::where('user_id', $user->id)->sole();
        $this->assertSame('phishing', $r->source);
        $this->assertSame($user->suspended_details, $r->details);

        // The customer gets category-specific copy, never the operator evidence.
        $public = $r->presentPublic();
        $this->assertStringContainsString('phishing', $public['explanation']);
        $this->assertStringContainsString('imitate another company', $public['fix_steps'][0]);
        $this->assertStringEndsWith('/policies/acceptable-use#prohibited', $public['docs_url']);
        $this->assertArrayNotHasKey('details', $public);
    }

    public function test_each_category_has_its_own_explanation_and_link(): void
    {
        $spam = $this->restrictionFor(SuspensionCategories::SPAM);
        $this->assertStringContainsString('unsolicited email', $spam->presentPublic()['explanation']);
        $this->assertStringEndsWith('/policies/acceptable-use#consent', $spam->presentPublic()['docs_url']);

        $fraud = $this->restrictionFor(SuspensionCategories::FRAUD);
        $this->assertStringContainsString('fraud or a scam', $fraud->presentPublic()['explanation']);

        $other = $this->restrictionFor(SuspensionCategories::OTHER);
        $this->assertSame(
            'Your account was suspended by the Sendscape Trust & Safety team. Sign-in is limited to account health and appeals, and nothing can be sent until the suspension is lifted.',
            $other->presentPublic()['explanation'],
        );
        $this->assertStringEndsWith('/policies/enforcement', $other->presentPublic()['docs_url']);
    }

    protected function restrictionFor(string $category): AccountRestriction
    {
        $user = User::factory()->create();
        $user->forceFill(User::suspendAttributes('Reason.', $category))->save();

        return AccountRestriction::where('user_id', $user->id)->sole();
    }

    public function test_the_category_defaults_to_other_and_is_validated(): void
    {
        $user = User::factory()->create();
        $this->suspendAsOperator($user, ['reason' => 'x', 'category' => 'not-a-category'])->assertStatus(422);
        $this->assertFalse($user->fresh()->isSuspended());

        $this->postJson("/api/superadmin/users/{$user->id}/suspend", ['reason' => 'Older caller.'])->assertOk();
        $this->assertSame('other', $user->fresh()->suspended_source);
    }

    public function test_lifting_clears_the_category_and_evidence(): void
    {
        $user = User::factory()->create();
        $this->suspendAsOperator($user, ['reason' => 'Spam.', 'category' => 'spam'])->assertOk();

        $this->postJson("/api/superadmin/users/{$user->id}/unsuspend")->assertOk();

        $user = $user->fresh();
        $this->assertNull($user->suspended_source);
        $this->assertNull($user->suspended_details);
        // The closed restriction keeps its category for the history.
        $this->assertSame('spam', AccountRestriction::where('user_id', $user->id)->sole()->source);
    }

    public function test_a_blocklist_sweep_defaults_to_spam_and_records_the_entry(): void
    {
        $user = User::factory()->create(['email' => 'a@wave.test']);
        $entry = app(DomainBlocklist::class)->block('wave.test', DomainBlocklist::KIND_EMAIL, 'wave');
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/blocked-domains/{$entry->id}/suspend-matches", ['reason' => 'spam wave'])
            ->assertOk()->assertJsonPath('data.suspended', 1);

        $user = $user->fresh();
        $this->assertSame('spam', $user->suspended_source);
        $this->assertSame('wave.test', $user->suspended_details['blocked_domain']);
    }

    public function test_only_abuse_categories_blocklist_released_domains(): void
    {
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function dissociateIdentityFromTenant(string $tenantName, string $domain): void {}

            public function deleteEmailIdentity(string $domain): void {}
        });

        $release = app(SuspendedDomainRelease::class);

        foreach (['spam' => true, 'aup_violation' => false, 'other' => false] as $category => $blocked) {
            $user = User::factory()->create();
            $user->forceFill(User::suspendAttributes('Reason.', $category))->save();
            $domain = Domain::create(['user_id' => $user->id, 'domain' => "{$category}-co.com", 'verification_status' => 'pending']);
            $domain->forceFill(['verification_status' => 'verified'])->save();

            $release->release($domain->fresh(), $user->fresh());

            $this->assertSame($blocked, BlockedDomain::where('domain', "{$category}-co.com")->exists(), $category);
        }
    }
}
