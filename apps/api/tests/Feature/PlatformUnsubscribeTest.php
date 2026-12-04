<?php

namespace Tests\Feature;

use App\Mail\AccountResumed;
use App\Models\Contact;
use App\Models\Suppression;
use App\Models\User;
use App\Services\PlatformMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PlatformUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    private function subscriber(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'notify_product_news' => true,
            'newsletter_consent_at' => now(),
        ])->save();

        return $user->fresh();
    }

    public function test_the_page_shows_a_masked_address(): void
    {
        $user = $this->subscriber();

        $this->getJson('/api/email-preferences/'.$user->newsletter_unsubscribe_token)
            ->assertOk()
            ->assertJsonPath('data.subscribed', true)
            // Enough to recognise yourself, not enough to harvest.
            ->assertJsonMissing(['email' => $user->email]);
    }

    public function test_an_unknown_token_is_a_404(): void
    {
        $this->getJson('/api/email-preferences/usr_nope')->assertNotFound();
    }

    public function test_unsubscribing_turns_off_only_product_news(): void
    {
        $user = $this->subscriber();

        $this->postJson('/api/email-preferences/'.$user->newsletter_unsubscribe_token)
            ->assertOk();

        $user->refresh();

        $this->assertFalse($user->notify_product_news);
        $this->assertNotNull($user->newsletter_unsubscribed_at);
        // Everything that is not marketing must survive.
        $this->assertTrue($user->notify_operational);
        $this->assertTrue($user->notify_usage_digest);
    }

    public function test_one_click_post_unsubscribes(): void
    {
        $user = $this->subscriber();

        $this->postJson('/api/email-preferences/'.$user->newsletter_unsubscribe_token.'/one-click')
            ->assertOk();

        $this->assertFalse($user->fresh()->notify_product_news);
    }

    public function test_one_click_get_redirects_a_human_to_the_confirm_page(): void
    {
        $user = $this->subscriber();
        $token = $user->newsletter_unsubscribe_token;

        $this->get('/api/email-preferences/'.$token.'/one-click')
            ->assertRedirectContains('/email-preferences/'.$token);

        // A GET is a preview, never the action itself.
        $this->assertTrue($user->fresh()->notify_product_news);
    }

    /**
     * Providers retry one-click POSTs. A second opt-out must not overwrite the
     * timestamp of the first.
     */
    public function test_unsubscribing_twice_keeps_the_first_timestamp(): void
    {
        $user = $this->subscriber();
        $token = $user->newsletter_unsubscribe_token;

        $this->postJson('/api/email-preferences/'.$token)->assertOk();
        $first = $user->fresh()->newsletter_unsubscribed_at;

        $this->travel(2)->minutes();
        $this->postJson('/api/email-preferences/'.$token)->assertOk();

        $this->assertEquals($first, $user->fresh()->newsletter_unsubscribed_at);
    }

    /**
     * The rule that keeps the two surfaces apart, tested from the platform
     * side: opting out of OUR mail must not touch a customer's own audience,
     * and must never write a suppression.
     */
    public function test_platform_unsubscribe_does_not_touch_contacts_or_suppressions(): void
    {
        $user = $this->subscriber();
        $contact = Contact::create(['user_id' => $user->id, 'email' => 'someone@example.com']);

        $this->postJson('/api/email-preferences/'.$user->newsletter_unsubscribe_token)->assertOk();

        $this->assertNull($contact->fresh()->unsubscribed_at);
        $this->assertSame(0, Suppression::count());
    }

    /** And from the customer side: their audience unsubscribe is not ours. */
    public function test_contact_unsubscribe_does_not_touch_the_users_own_preference(): void
    {
        $user = $this->subscriber();
        $contact = Contact::create(['user_id' => $user->id, 'email' => 'someone@example.com']);

        $this->postJson('/api/unsubscribe/'.$contact->unsubscribe_token)->assertOk();

        $this->assertNotNull($contact->fresh()->unsubscribed_at);
        $this->assertTrue($user->fresh()->notify_product_news);
    }

    /** The two token spaces must not be interchangeable. */
    public function test_the_two_token_types_are_not_accepted_by_each_others_routes(): void
    {
        $user = $this->subscriber();
        $contact = Contact::create(['user_id' => $user->id, 'email' => 'someone@example.com']);

        $this->getJson('/api/email-preferences/'.$contact->unsubscribe_token)->assertNotFound();
        $this->getJson('/api/unsubscribe/'.$user->newsletter_unsubscribe_token)->assertNotFound();
    }

    public function test_service_mail_still_reaches_an_unsubscribed_user(): void
    {
        Mail::fake();

        $user = $this->subscriber();
        $this->postJson('/api/email-preferences/'.$user->newsletter_unsubscribe_token)->assertOk();

        $mailer = app(PlatformMailer::class);
        $user->refresh();

        $this->assertTrue($mailer->send($user, 'domain.verified', new AccountResumed($user)));
        $this->assertTrue($mailer->send($user, 'account.resumed', new AccountResumed($user)));
        $this->assertTrue($mailer->send($user, 'security.password_changed', new AccountResumed($user)));

        // ...but the thing they opted out of does not.
        $this->assertFalse($mailer->send($user, 'news.announcement', new AccountResumed($user)));
    }

    public function test_a_purged_tombstone_cannot_be_reached_by_token(): void
    {
        $user = $this->subscriber();
        $token = $user->newsletter_unsubscribe_token;
        $user->forceFill(['purged_at' => now()])->save();

        $this->getJson('/api/email-preferences/'.$token)->assertNotFound();
    }

    public function test_registering_with_consent_records_it(): void
    {
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Opted In',
            'email' => 'optedin@example.com',
            'password' => 'password123',
            'newsletter' => true,
        ])->assertCreated();

        $user = User::where('email', 'optedin@example.com')->firstOrFail();

        $this->assertTrue($user->notify_product_news);
        $this->assertNotNull($user->newsletter_consent_at);
        $this->assertNotNull($user->newsletter_consent_ip);
    }

    public function test_registering_without_ticking_the_box_records_no_consent(): void
    {
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Opted Out',
            'email' => 'optedout@example.com',
            'password' => 'password123',
        ])->assertCreated();

        $user = User::where('email', 'optedout@example.com')->firstOrFail();

        $this->assertFalse($user->notify_product_news);
        $this->assertNull($user->newsletter_consent_at);
    }
}
