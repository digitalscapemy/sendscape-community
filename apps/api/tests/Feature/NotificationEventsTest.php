<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Mail\AccountPaused;
use App\Mail\AccountUnderReview;
use App\Mail\DomainStatusChanged;
use App\Mail\QuotaAlert;
use App\Mail\ReputationWarning;
use App\Mail\SecurityAlert;
use App\Mail\VerifyEmailMail;
use App\Mail\WelcomeEmail;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\DomainAlerts;
use App\Services\QuotaAlerts;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The wiring between "something happened" and "the customer was told".
 * PlatformMailerTest covers the gate itself; this covers the call sites.
 */
class NotificationEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function seedLogs(User $user, string $status, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            SendLog::create([
                'user_id' => $user->id,
                'from_address' => 'hi@example.com',
                'to_address' => "dest{$i}@example.com",
                'subject' => 'Hi',
                'channel' => 'api',
                'status' => $status,
            ]);
        }
    }

    /**
     * The kill switch used to be completely silent. It must not be again -
     * and the notice must survive the operational preference being off,
     * because sending having stopped is service status, not marketing.
     */
    public function test_the_kill_switch_emails_the_customer_even_with_alerts_off(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['notify_operational' => false])->save();

        // Enough volume for the pause backstop, well past AWS's 0.1%.
        $this->seedLogs($user, 'accepted', 1000);
        $this->seedLogs($user, 'complained', 5);

        app(SuppressionService::class)->evaluateReputation($user);

        $this->assertTrue($user->fresh()->is_paused);
        Mail::assertQueued(AccountPaused::class, 1);
    }

    /** One spam click on a small account is a warning, not a kill switch. */
    public function test_a_single_complaint_warns_but_does_not_pause(): void
    {
        $user = User::factory()->create();
        // 1 in 500 = 0.2%: over the 0.1% rate, but only one complaint.
        $this->seedLogs($user, 'accepted', 499);
        $this->seedLogs($user, 'complained', 1);

        app(SuppressionService::class)->evaluateReputation($user);

        $this->assertFalse($user->fresh()->is_paused);
        Mail::assertQueued(ReputationWarning::class, 1);

        $this->seedLogs($user, 'complained', 1);
        app(SuppressionService::class)->evaluateReputation($user);

        // 2 in 501: over the limit, so a review - but under 1,000 sends,
        // so sending continues.
        $this->assertFalse($user->fresh()->is_paused, 'two complaints on 500 sends must not pause');
        $this->assertNotNull($user->openReview(), 'the second one opens a review');
        Mail::assertQueued(AccountUnderReview::class, 1);
    }

    public function test_pausing_an_already_paused_account_does_not_email_again(): void
    {
        $user = User::factory()->create();
        $this->seedLogs($user, 'accepted', 1000);
        $this->seedLogs($user, 'complained', 5);

        app(SuppressionService::class)->evaluateReputation($user);
        app(SuppressionService::class)->evaluateReputation($user);

        Mail::assertQueued(AccountPaused::class, 1);
    }

    /**
     * The warning has to arrive while the customer can still act on it - so
     * over half the limit, but under the limit that would pause them.
     */
    public function test_a_climbing_bounce_rate_warns_before_the_kill_switch(): void
    {
        $user = User::factory()->create();

        // 4 bounces in 104 = 3.8%: over the 2.5% warning line, under the 5% cap.
        $this->seedLogs($user, 'accepted', 100);
        $this->seedLogs($user, 'bounced', 4);

        app(SuppressionService::class)->evaluateReputation($user);

        $this->assertFalse($user->fresh()->is_paused);
        Mail::assertQueued(ReputationWarning::class, 1);
    }

    public function test_the_reputation_warning_is_sent_once_a_day(): void
    {
        $user = User::factory()->create();
        $this->seedLogs($user, 'accepted', 100);
        $this->seedLogs($user, 'bounced', 4);

        app(SuppressionService::class)->evaluateReputation($user);
        app(SuppressionService::class)->evaluateReputation($user);

        Mail::assertQueued(ReputationWarning::class, 1);
    }

    public function test_the_reputation_warning_respects_the_operational_preference(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['notify_operational' => false])->save();

        $this->seedLogs($user, 'accepted', 100);
        $this->seedLogs($user, 'bounced', 4);

        app(SuppressionService::class)->evaluateReputation($user);

        Mail::assertNotQueued(ReputationWarning::class);
    }

    public function test_a_domain_reaching_verified_emails_once(): void
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.test',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
        ]);

        $alerts = app(DomainAlerts::class);

        // Transition pending -> verified.
        $alerts->afterStatusCheck($domain, 'pending', 'pending');
        // The dashboard re-checks every 15s; already-verified must stay quiet.
        $alerts->afterStatusCheck($domain, 'verified', 'success');

        Mail::assertQueued(DomainStatusChanged::class, 1);
    }

    public function test_a_failed_domain_emails_once(): void
    {
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'broken.test',
            'verification_status' => 'pending',
            'dkim_status' => 'failed',
        ]);

        app(DomainAlerts::class)->afterStatusCheck($domain, 'pending', 'pending');
        app(DomainAlerts::class)->afterStatusCheck($domain, 'pending', 'failed');

        Mail::assertQueued(DomainStatusChanged::class, 1);
    }

    public function test_registering_sends_the_code_and_holds_the_welcome_until_verified(): void
    {
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'New Person',
            'email' => 'new@example.com',
            'password' => 'password123',
        ])->assertCreated();

        Mail::assertQueued(VerifyEmailMail::class, 1);
        Mail::assertNotQueued(WelcomeEmail::class);
    }

    public function test_changing_the_password_raises_a_security_alert(): void
    {
        $user = User::factory()->create(['password' => 'oldpassword']);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/password', [
            'current_password' => 'oldpassword',
            'password' => 'brandnewpassword',
            'password_confirmation' => 'brandnewpassword',
        ])->assertOk();

        Mail::assertQueued(
            SecurityAlert::class,
            fn ($m) => $m->event === 'security.password_changed'
        );
    }

    public function test_creating_and_revoking_an_api_key_each_raise_a_security_alert(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $created = $this->postJson('/api/api-keys', ['name' => 'Production'])->assertCreated();

        Mail::assertQueued(
            SecurityAlert::class,
            fn ($m) => $m->event === 'security.api_key_created'
        );

        $this->deleteJson('/api/api-keys/'.$created->json('data.id'))->assertOk();

        Mail::assertQueued(
            SecurityAlert::class,
            fn ($m) => $m->event === 'security.api_key_revoked'
        );
    }

    public function test_creating_smtp_credentials_raises_a_security_alert(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/smtp-credentials', ['label' => 'Laptop'])->assertCreated();

        Mail::assertQueued(
            SecurityAlert::class,
            fn ($m) => $m->event === 'security.smtp_credential_created'
        );
    }

    /**
     * Security is the category with no column at all. Turning off every
     * toggle the user actually has must not silence it.
     */
    public function test_security_alerts_survive_every_preference_being_off(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'notify_operational' => false,
            'notify_usage_digest' => false,
            'notify_product_news' => false,
        ])->save();

        Sanctum::actingAs($user);

        $this->postJson('/api/api-keys', ['name' => 'Still notified'])->assertCreated();

        Mail::assertQueued(SecurityAlert::class, 1);
    }

    public function test_quota_alerts_respect_the_operational_preference(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['notify_operational' => false])->save();

        app(QuotaAlerts::class)->afterRejection($user, SendRejected::quotaExceeded('daily'));

        Mail::assertNothingQueued();
    }

    public function test_a_daily_quota_rejection_emails_once_a_day(): void
    {
        $user = User::factory()->create();

        $alerts = app(QuotaAlerts::class);
        $alerts->afterRejection($user, SendRejected::quotaExceeded('daily'));
        $alerts->afterRejection($user, SendRejected::quotaExceeded('daily'));

        Mail::assertQueued(QuotaAlert::class, 1);
    }

    /**
     * The daily and monthly exhaustion notices are separate events with
     * separate dedupe scopes - one must not swallow the other.
     */
    public function test_daily_and_monthly_exhaustion_are_separate_notices(): void
    {
        $user = User::factory()->create();

        $alerts = app(QuotaAlerts::class);
        $alerts->afterRejection($user, SendRejected::quotaExceeded('daily'));
        $alerts->afterRejection($user, SendRejected::quotaExceeded('monthly'));

        Mail::assertQueued(QuotaAlert::class, 2);
    }

    public function test_a_non_quota_rejection_emails_nothing(): void
    {
        $user = User::factory()->create();

        app(QuotaAlerts::class)->afterRejection($user, SendRejected::paused());

        Mail::assertNothingQueued();
    }
}
