<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationPreferencesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_endpoints_require_authentication(): void
    {
        $this->getJson('/api/settings/notifications')->assertUnauthorized();
        $this->patchJson('/api/settings/notifications', ['key' => 'operational', 'enabled' => false])
            ->assertUnauthorized();
    }

    public function test_defaults_are_alerts_on_and_newsletter_off(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/settings/notifications')
            ->assertOk()
            ->assertJsonPath('data.notifications.operational', true)
            ->assertJsonPath('data.notifications.security', true)
            ->assertJsonPath('data.notifications.usage_digest', true)
            ->assertJsonPath('data.notifications.product_news', false);
    }

    public function test_preferences_ride_along_on_the_auth_response(): void
    {
        Sanctum::actingAs(User::factory()->create());

        // The Settings page renders straight from this, with no extra fetch.
        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.notifications.operational', true)
            ->assertJsonPath('data.notifications.product_news', false);
    }

    public function test_each_toggleable_key_can_be_flipped(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach (['operational', 'usage_digest', 'product_news'] as $key) {
            $target = $key === 'product_news';

            $this->patchJson('/api/settings/notifications', ['key' => $key, 'enabled' => $target])
                ->assertOk()
                ->assertJsonPath("data.notifications.{$key}", $target);
        }

        $user->refresh();

        $this->assertFalse($user->notify_operational);
        $this->assertFalse($user->notify_usage_digest);
        $this->assertTrue($user->notify_product_news);
    }

    /**
     * The locked row in the UI is a rendering of a server rule, not the rule
     * itself - a hand-rolled request must not be able to silence security mail.
     */
    public function test_security_cannot_be_toggled(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/settings/notifications', ['key' => 'security', 'enabled' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors('key');
    }

    public function test_an_unknown_key_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/settings/notifications', ['key' => 'nonsense', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('key');
    }

    public function test_opting_into_the_newsletter_records_demonstrable_consent(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/settings/notifications', ['key' => 'product_news', 'enabled' => true])
            ->assertOk();

        $user->refresh();

        $this->assertTrue($user->notify_product_news);
        $this->assertNotNull($user->newsletter_consent_at);
        $this->assertNotNull($user->newsletter_consent_ip);

        $this->patchJson('/api/settings/notifications', ['key' => 'product_news', 'enabled' => false])
            ->assertOk();

        $user->refresh();

        $this->assertFalse($user->notify_product_news);
        $this->assertNotNull($user->newsletter_unsubscribed_at);
    }

    public function test_every_user_gets_an_unsubscribe_token_on_creation(): void
    {
        $user = User::factory()->create();

        $this->assertNotNull($user->newsletter_unsubscribe_token);
        $this->assertStringStartsWith('usr_', $user->newsletter_unsubscribe_token);
    }

    /**
     * Clone of BillingApiTest's wallet regression: none of these columns is in
     * $fillable, so a register payload must not be able to reach them - least
     * of all newsletter consent, which would be a fabricated PDPA record.
     */
    public function test_notification_columns_are_not_mass_assignable(): void
    {
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Mass Assign',
            'email' => 'mass@example.com',
            'password' => 'password123',
            'notify_operational' => false,
            'notify_usage_digest' => false,
            'notify_product_news' => true,
            'newsletter_consent_at' => '2020-01-01 00:00:00',
            'newsletter_consent_ip' => '1.2.3.4',
        ])->assertCreated();

        $user = User::where('email', 'mass@example.com')->firstOrFail();

        $this->assertTrue($user->notify_operational);
        $this->assertTrue($user->notify_usage_digest);
        $this->assertFalse($user->notify_product_news);
        $this->assertNull($user->newsletter_consent_at);
        $this->assertNull($user->newsletter_consent_ip);
    }

    public function test_the_profile_endpoint_ignores_notification_fields(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/settings/profile', [
            'name' => 'Renamed',
            'notify_operational' => false,
            'notify_product_news' => true,
        ])->assertOk();

        $user->refresh();

        $this->assertSame('Renamed', $user->name);
        $this->assertTrue($user->notify_operational);
        $this->assertFalse($user->notify_product_news);
    }
}
