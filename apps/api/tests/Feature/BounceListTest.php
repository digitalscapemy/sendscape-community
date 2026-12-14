<?php

namespace Tests\Feature;

use App\Mail\AccountPaused;
use App\Mail\AccountUnderReview;
use App\Models\AccountRestriction;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The customer's bounced-address list (2026-12-05): hard bounces only, one
 * row per address, the last 30 days, sandbox excluded, and never another
 * account's addresses.
 */
class BounceListTest extends TestCase
{
    use RefreshDatabase;

    private function bounce(User $user, string $address, array $extra = []): void
    {
        // forceFill, not create(): created_at is not fillable, so mass assignment
        // silently drops it and every row would be stamped "now".
        $log = new SendLog;
        $log->forceFill(array_merge([
            'user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => $address,
            'subject' => 'Hi', 'channel' => 'api', 'status' => 'bounced',
            'created_at' => now(),
        ], $extra))->save();
    }

    public function test_lists_each_hard_bounced_address_once_with_its_count(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->bounce($user, 'dead@x.test', ['bounce_type' => 'Permanent']);
        $this->bounce($user, 'dead@x.test', ['bounce_type' => 'Permanent']);
        $this->bounce($user, 'gone@x.test', ['bounce_type' => 'Undetermined']);

        $res = $this->getJson('/api/bounces')->assertOk();

        $this->assertSame(2, $res->json('total'));
        $dead = collect($res->json('data'))->firstWhere('address', 'dead@x.test');
        $this->assertSame(2, $dead['bounces']);
        $this->assertSame('Permanent', $dead['bounce_type']);
        $this->assertSame(30, $res->json('window_days'));
    }

    public function test_soft_bounces_sandbox_and_old_bounces_are_not_listed(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->bounce($user, 'full-inbox@x.test', ['bounce_type' => 'Transient']);
        $this->bounce($user, 'sandbox@x.test', ['bounce_type' => 'Permanent', 'channel' => 'sandbox']);
        $this->bounce($user, 'old@x.test', ['bounce_type' => 'Permanent', 'created_at' => now()->subDays(31)]);
        $this->bounce($user, 'kept@x.test', ['bounce_type' => 'Permanent']);

        $res = $this->getJson('/api/bounces')->assertOk();

        $this->assertSame(['kept@x.test'], collect($res->json('data'))->pluck('address')->all());
    }

    public function test_another_accounts_bounces_are_never_visible(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $this->bounce($other, 'theirs@x.test', ['bounce_type' => 'Permanent']);
        Sanctum::actingAs($me);

        $res = $this->getJson('/api/bounces')->assertOk();

        $this->assertSame(0, $res->json('total'));
        $this->assertSame([], $res->json('data'));
    }

    public function test_csv_export_has_a_header_and_the_hard_bounced_addresses(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->bounce($user, 'dead@x.test', ['bounce_type' => 'Permanent']);

        $csv = $this->get('/api/bounces/export.csv')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->streamedContent();

        $this->assertStringStartsWith("address,bounce_type,bounce_sub_type,bounces,last_bounced_at\n", $csv);
        $this->assertStringContainsString('dead@x.test,Permanent', $csv);
    }

    public function test_the_pause_and_review_emails_link_to_the_bounced_list(): void
    {
        $user = User::factory()->create();
        $restriction = new AccountRestriction;
        $restriction->forceFill([
            'user_id' => $user->id, 'type' => AccountRestriction::PAUSE, 'source' => 'reputation',
            'reason' => 'Hard bounce rate over the limit.', 'details' => [], 'started_at' => now(),
        ])->save();

        $paused = (new AccountPaused($user, $restriction))->templateVars();
        $review = (new AccountUnderReview($user, $restriction))->templateVars();

        $this->assertStringEndsWith('/user/suppressions?tab=bounced', $paused['bounces_url']);
        $this->assertSame($paused['bounces_url'], $review['bounces_url']);
    }
}
