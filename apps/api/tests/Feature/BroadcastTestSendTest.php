<?php

namespace Tests\Feature;

use App\Models\BroadcastRecipient;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BroadcastTestSendTest extends TestCase
{
    use RefreshDatabase;

    protected $ses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ses = new class extends SesClient
        {
            public array $sent = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent[] = compact('from', 'to', 'subject', 'html', 'replyTo', 'headers');

                return 'fake-'.count($this->sent);
            }
        };
        $this->app->instance(SesClient::class, $this->ses);
    }

    protected function draft(array $over = [], array $userAttrs = []): array
    {
        $user = User::factory()->create(array_merge(['email' => 'owner@example.com'], $userAttrs));
        Domain::create(['user_id' => $user->id, 'domain' => 'example.com', 'verification_status' => 'verified', 'dkim_status' => 'success', 'sending_enabled' => true]);
        $broadcast = $user->broadcasts()->create(array_merge([
            'from_address' => 'news@example.com', 'from_name' => 'News', 'subject' => 'Hi {{first_name|there}}',
            'html' => '<p>Hello {{first_name|friend}}</p>', 'editor_mode' => 'rich', 'audience_type' => 'all',
        ], $over));
        Sanctum::actingAs($user);

        return [$user, $broadcast];
    }

    public function test_the_test_goes_to_the_owner_by_default_through_the_customers_domain_with_an_inert_unsubscribe_link(): void
    {
        [$user, $broadcast] = $this->draft();
        $ana = $user->contacts()->create(['email' => 'ana@dest.com', 'first_name' => 'Ana']);

        $this->postJson("/api/broadcasts/{$broadcast->id}/test")
            ->assertOk()
            ->assertJsonPath('data.sent', ['owner@example.com'])
            ->assertJsonPath('data.failed', []);

        $this->assertCount(1, $this->ses->sent);
        $mail = $this->ses->sent[0];
        $this->assertSame(['owner@example.com'], $mail['to']);
        $this->assertSame('[TEST] Hi Ana', $mail['subject'], 'rendered with the first audience contact');
        $this->assertStringContainsString('Hello Ana', $mail['html']);
        $this->assertStringContainsString('/unsubscribe/test', $mail['html']);
        $this->assertStringNotContainsString($ana->unsubscribe_token, $mail['html'], 'a real token is never mailed to a tester');
        $this->assertNull($mail['headers'], 'no List-Unsubscribe pointing at an inert token');

        $log = SendLog::where('channel', 'broadcast')->first();
        $this->assertSame('[TEST] Hi Ana', $log->subject);
        $this->assertSame('accepted', $log->status);
        $this->assertSame(0, BroadcastRecipient::count());
        $this->assertSame(0, QuotaCounter::currentMarketingMonthCount($user));
        $this->assertSame('draft', $broadcast->fresh()->status);
    }

    public function test_up_to_three_addresses_each_reported_and_a_suppressed_one_fails_alone(): void
    {
        [$user, $broadcast] = $this->draft();
        $user->suppressions()->create(['address' => 'bad@example.com', 'reason' => 'bounce']);

        $this->postJson("/api/broadcasts/{$broadcast->id}/test", ['to' => ['a@example.com', 'bad@example.com', 'A@example.com']])
            ->assertOk()
            ->assertJsonPath('data.sent', ['a@example.com'])
            ->assertJsonPath('data.failed.0.to', 'bad@example.com');
        $this->assertCount(1, $this->ses->sent);

        $this->postJson("/api/broadcasts/{$broadcast->id}/test", ['to' => ['a@x.com', 'b@x.com', 'c@x.com', 'd@x.com']])->assertStatus(422);
        $this->postJson("/api/broadcasts/{$broadcast->id}/test", ['to' => ['not-an-email']])->assertStatus(422);
    }

    public function test_a_test_send_costs_transactional_quota_per_recipient_that_went_out(): void
    {
        [$user, $broadcast] = $this->draft();
        $user->suppressions()->create(['address' => 'bad@example.com', 'reason' => 'bounce']);

        $this->postJson("/api/broadcasts/{$broadcast->id}/test", ['to' => ['a@example.com', 'b@example.com', 'bad@example.com']])
            ->assertOk();

        // Three reserved, the suppressed one handed back.
        $this->assertSame(2, QuotaCounter::currentDayCount($user));
        $this->assertSame(2, QuotaCounter::currentMonthCount($user));
    }

    public function test_a_test_send_is_refused_when_the_quota_cannot_cover_it(): void
    {
        [$user, $broadcast] = $this->draft([], ['daily_limit' => 2]);

        $this->postJson("/api/broadcasts/{$broadcast->id}/test", ['to' => ['a@example.com', 'b@example.com', 'c@example.com']])
            ->assertStatus(429)
            ->assertJsonPath('error', 'quota_exceeded');

        $this->assertCount(0, $this->ses->sent);
        $this->assertSame(0, QuotaCounter::currentDayCount($user));
    }

    public function test_preconditions(): void
    {
        [$user, $broadcast] = $this->draft(['subject' => null]);
        $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertStatus(422);

        $broadcast->update(['subject' => 'Hi', 'from_address' => 'news@unverified.com']);
        $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertStatus(422);

        $broadcast->update(['from_address' => 'news@example.com']);
        $broadcast->forceFill(['status' => 'sent'])->save();
        $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertStatus(409);

        $broadcast->forceFill(['status' => 'scheduled'])->save();
        $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertOk();

        $user->forceFill(['is_paused' => true, 'paused_reason' => 'x'])->save();
        $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertStatus(403);
    }

    public function test_unverified_email_and_the_rate_limit(): void
    {
        [$user, $broadcast] = $this->draft(['subject' => 'Hi'], ['email_verified_at' => null]);
        $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertStatus(403);
        $this->assertCount(0, $this->ses->sent);

        $user->forceFill(['email_verified_at' => now()])->save();
        Sanctum::actingAs($user->fresh());
        // The throttle runs ahead of every other middleware (Laravel's priority
        // list), so the refused call above already spent one of the six.
        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertOk();
        }
        $this->postJson("/api/broadcasts/{$broadcast->id}/test")->assertStatus(429);
    }
}
