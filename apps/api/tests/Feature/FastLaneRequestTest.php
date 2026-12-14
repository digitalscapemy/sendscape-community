<?php

namespace Tests\Feature;

use App\Mail\FastLaneDecision;
use App\Models\AccountRestriction;
use App\Models\ApiKey;
use App\Models\DeferredSend;
use App\Models\Domain;
use App\Models\FastLaneRequest;
use App\Models\SendStream;
use App\Models\User;
use App\Services\FastLane;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Per-domain fast lane: request with evidence, operator review, automatic revocation. */
class FastLaneRequestTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                return 'fake';
            }
        });

        $this->user = User::factory()->create();
        $this->user->forceFill(['plan' => 'starter'])->save();
        $this->domain = $this->verifiedDomain($this->user, 'example.com');
    }

    protected function verifiedDomain(User $user, string $name): Domain
    {
        return Domain::create([
            'user_id' => $user->id, 'domain' => $name, 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    protected function evidence(array $over = []): array
    {
        return array_merge([
            'use_case' => 'notifications',
            'use_case_detail' => 'Order and shipping updates for our online shop customers.',
            'daily_volume' => 20000,
            'peak_per_hour' => 5000,
            'list_source' => 'Customers who placed an order on our checkout page.',
            'unsubscribe' => 'Account settings page and a footer link.',
            'website_url' => 'https://shop.example.com',
            'sample_subject' => 'Your order #1234 has shipped',
            'sample_body' => '<p>Hi Alex, your order is on its way.</p>',
        ], $over);
    }

    protected function request(): FastLaneRequest
    {
        Sanctum::actingAs($this->user);
        $this->postJson("/api/domains/{$this->domain->id}/fast-lane", $this->evidence())->assertCreated()
            ->assertJsonPath('data.request.status', 'pending');

        return FastLaneRequest::sole();
    }

    public function test_free_plans_cannot_request_and_see_why(): void
    {
        $this->user->forceFill(['plan' => 'free'])->save();
        Sanctum::actingAs($this->user);

        $this->getJson("/api/domains/{$this->domain->id}/fast-lane")->assertOk()
            ->assertJsonPath('data.fast_lane_at', null)
            ->assertJsonPath('data.blockers.0', 'Fast lane is available on paid plans.');

        $this->postJson("/api/domains/{$this->domain->id}/fast-lane", $this->evidence())->assertStatus(422)
            ->assertJsonPath('error', 'not_eligible');
        $this->assertSame(0, FastLaneRequest::count());
    }

    public function test_evidence_is_required_and_one_request_waits_at_a_time(): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson("/api/domains/{$this->domain->id}/fast-lane", $this->evidence(['list_source' => '', 'website_url' => 'not a url']))
            ->assertStatus(422)->assertJsonValidationErrors(['list_source', 'website_url']);

        $this->request();
        $this->postJson("/api/domains/{$this->domain->id}/fast-lane", $this->evidence())->assertStatus(422)
            ->assertJsonPath('message', 'A request for this domain is already waiting for review.');

        // Someone else's domain is a 404.
        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->getJson("/api/domains/{$this->domain->id}/fast-lane")->assertNotFound();
    }

    public function test_an_operator_approves_and_the_domain_gets_fast_lane(): void
    {
        $request = $this->request();

        Sanctum::actingAs($this->user);
        $this->getJson('/api/superadmin/fast-lane-requests')->assertForbidden();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson('/api/superadmin/fast-lane-requests')->assertOk()
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('data.0.domain', 'example.com')
            ->assertJsonPath('data.0.sample_subject', 'Your order #1234 has shipped');

        $this->postJson("/api/superadmin/fast-lane-requests/{$request->id}/approve", ['note' => 'Welcome.'])->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->postJson("/api/superadmin/fast-lane-requests/{$request->id}/approve")->assertStatus(409);

        $this->assertNotNull($this->domain->fresh()->fast_lane_at);
        Mail::assertQueued(FastLaneDecision::class, fn ($m) => $m->outcome === 'approved' && $m->templateVars()['note'] === 'Welcome.');
    }

    public function test_a_rejection_needs_a_reason_and_mails_it(): void
    {
        $request = $this->request();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/fast-lane-requests/{$request->id}/reject")->assertStatus(422);
        $this->postJson("/api/superadmin/fast-lane-requests/{$request->id}/reject", ['note' => 'Add an unsubscribe link first.'])->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertNull($this->domain->fresh()->fast_lane_at);
        Mail::assertQueued(FastLaneDecision::class, fn ($m) => $m->outcome === 'rejected');

        // The customer may try again.
        Sanctum::actingAs($this->user);
        $this->getJson("/api/domains/{$this->domain->id}/fast-lane")->assertJsonPath('data.blockers', [])
            ->assertJsonPath('data.request.review_note', 'Add an unsubscribe link first.');
    }

    public function test_a_review_takes_fast_lane_off_every_domain(): void
    {
        $request = $this->request();
        app(FastLane::class)->approve($request, User::factory()->superadmin()->create(), null);
        $second = $this->verifiedDomain($this->user, 'second.com');
        $second->forceFill(['fast_lane_at' => now()])->save();

        $review = new AccountRestriction;
        $review->forceFill([
            'user_id' => $this->user->id, 'type' => AccountRestriction::REVIEW, 'source' => 'reputation',
            'reason' => 'Bounce rate', 'started_at' => now(),
        ])->save();

        $this->assertNull($this->domain->fresh()->fast_lane_at);
        $this->assertNull($second->fresh()->fast_lane_at);
        $this->assertSame('revoked', $request->fresh()->status);
        $this->assertSame('Your account went under review.', $request->fresh()->revoke_reason);
        // Sending carries on under review: a "fast lane is off" email reads
        // like a ban, so automatic revocations stay silent.
        Mail::assertNotQueued(FastLaneDecision::class, fn ($m) => $m->outcome === 'revoked');
    }

    public function test_a_pause_takes_fast_lane_off_without_a_fast_lane_email(): void
    {
        $request = $this->request();
        app(FastLane::class)->approve($request, User::factory()->superadmin()->create(), null);

        $pause = new AccountRestriction;
        $pause->forceFill([
            'user_id' => $this->user->id, 'type' => AccountRestriction::PAUSE, 'source' => 'reputation',
            'reason' => 'Bounce rate', 'started_at' => now(),
        ])->save();

        $this->assertNull($this->domain->fresh()->fast_lane_at);
        $this->assertSame('Sending was paused on your account.', $request->fresh()->revoke_reason);
        // The pause has its own email; this one would only be a second scare.
        Mail::assertNotQueued(FastLaneDecision::class, fn ($m) => $m->outcome === 'revoked');
    }

    public function test_an_operator_switch_off_still_mails_the_customer(): void
    {
        $this->domain->forceFill(['fast_lane_at' => now()])->save();

        $this->assertTrue(app(FastLane::class)->revoke($this->domain, 'Switched off by Sendscape support.', User::factory()->superadmin()->create()));

        Mail::assertQueued(FastLaneDecision::class, fn ($m) => $m->outcome === 'revoked');
    }

    public function test_a_withdrawn_request_frees_the_domain(): void
    {
        $this->request();
        $this->deleteJson("/api/domains/{$this->domain->id}/fast-lane")->assertOk()
            ->assertJsonPath('data.request.status', 'withdrawn')
            ->assertJsonPath('data.blockers', []);
    }

    public function test_a_fast_lane_domain_skips_the_bulk_guard_and_others_do_not(): void
    {
        Queue::fake();
        config(['bulk.subject_threshold' => 3, 'marketing.staged.waves' => [1, 5]]);
        $this->domain->forceFill(['fast_lane_at' => now()])->save();
        $this->verifiedDomain($this->user, 'slow.com');
        [, $key] = ApiKey::mint($this->user, 'k');

        $send = function (string $from, int $i) use ($key) {
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();

            return $this->withToken($key)->postJson('/v1/emails', ['from' => $from, 'to' => ["r{$i}@dest.com"], 'subject' => 'Sale', 'text' => 'Hi'])
                ->assertStatus(202)->json('status');
        };

        // Fast lane: queued on the fastlane workers (never staged), no stream.
        foreach (range(1, 5) as $i) {
            $send('a@example.com', $i);
        }
        $this->assertSame(0, SendStream::count());
        $this->assertTrue(DeferredSend::get()->every(fn ($d) => ($d->payload['fast_lane'] ?? false) && ! isset($d->payload['bulk_stream'])));

        // The same blast from the other domain is staged.
        $statuses = array_map(fn ($i) => $send('a@slow.com', $i), range(10, 14));
        $this->assertSame(1, SendStream::count());
        $this->assertContains('queued', $statuses);
        $this->assertTrue(DeferredSend::get()->contains(fn ($d) => isset($d->payload['bulk_stream'])));
    }

    public function test_a_request_cannot_be_approved_once_the_account_is_restricted(): void
    {
        $request = $this->request();

        $r = new AccountRestriction;
        $r->forceFill(['user_id' => $this->user->id, 'type' => AccountRestriction::REVIEW, 'reason' => 'x', 'source' => 'system', 'started_at' => now()])->save();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/fast-lane-requests/{$request->id}/approve")->assertStatus(409);

        $this->assertSame('withdrawn', $request->fresh()->status);
        $this->assertNull($this->domain->fresh()->fast_lane_at);
    }

    public function test_a_request_cannot_be_approved_after_the_domain_moved(): void
    {
        $request = $this->request();
        $this->domain->forceFill(['user_id' => User::factory()->create()->id])->save();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/fast-lane-requests/{$request->id}/approve")->assertStatus(409);

        $this->assertSame('withdrawn', $request->fresh()->status);
        $this->assertNull($this->domain->fresh()->fast_lane_at);
    }

    /** SES fake that also survives domain create/remove (teardown, restore). */
    protected function domainSes(): void
    {
        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function createDomainIdentity(string $domain): array
            {
                return ['tokens' => ['t1', 't2', 't3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

            public function deleteEmailIdentity(string $domain): void {}
        });
    }

    public function test_removing_a_domain_takes_fast_lane_off_and_a_re_add_starts_over(): void
    {
        $this->domainSes();
        $request = $this->request();
        app(FastLane::class)->approve($request, User::factory()->superadmin()->create(), null);
        $this->assertNotNull($this->domain->fresh()->fast_lane_at);

        Sanctum::actingAs($this->user);
        $this->deleteJson("/api/domains/{$this->domain->id}")->assertOk();

        $trashed = Domain::withTrashed()->find($this->domain->id);
        $this->assertTrue($trashed->trashed());
        $this->assertNull($trashed->fast_lane_at);
        $this->assertSame('revoked', $request->fresh()->status);
        Mail::assertNotQueued(FastLaneDecision::class, fn ($m) => $m->outcome === 'revoked');

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'example.com'])->assertCreated();
        $restored = Domain::where('domain', 'example.com')->sole();
        $this->assertSame($this->domain->id, $restored->id);
        $this->assertNull($restored->fast_lane_at);
    }

    public function test_a_pending_request_is_withdrawn_when_the_domain_is_removed(): void
    {
        $this->domainSes();
        $request = $this->request();

        $this->deleteJson("/api/domains/{$this->domain->id}")->assertOk();

        $this->assertSame('withdrawn', $request->fresh()->status);
    }

    public function test_a_restore_clears_a_stamp_left_on_a_trashed_row(): void
    {
        // Rows removed before remove() cleared the stamp still carry it.
        $this->domainSes();
        $this->domain->forceFill(['fast_lane_at' => now()])->save();
        $this->domain->delete();

        Sanctum::actingAs($this->user);
        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'example.com'])->assertCreated();

        $this->assertNull(Domain::where('domain', 'example.com')->sole()->fast_lane_at);
    }

    public function test_revoke_all_reaches_soft_deleted_domains(): void
    {
        $this->domain->forceFill(['fast_lane_at' => now()])->save();
        $this->domain->delete();

        $this->assertSame(1, app(FastLane::class)->revokeAllFor($this->user, 'Your account went under review.'));
        $this->assertNull(Domain::withTrashed()->find($this->domain->id)->fast_lane_at);
        // Nothing to tell the customer about a domain they already removed.
        Mail::assertNotQueued(FastLaneDecision::class);
    }
}
