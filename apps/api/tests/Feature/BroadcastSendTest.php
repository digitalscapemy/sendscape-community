<?php

namespace Tests\Feature;

use App\Jobs\SendBroadcastChunk;
use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * End-to-end broadcast fan-out. Queue runs sync in tests, so POST /send
 * executes PrepareBroadcast + every SendBroadcastChunk inline.
 */
class BroadcastSendTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $fakeSes;

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketing.send_delay_ms' => 0]);
        $this->fakeSes = $this->fakeSes();
        $this->app->instance(SesClient::class, $this->fakeSes);
    }

    /** Capturing fake: records every sendEmail call. */
    protected function fakeSes(): SesClient
    {
        return new class extends SesClient
        {
            public array $sent = [];

            public ?string $failFor = null;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                if ($this->failFor !== null && in_array($this->failFor, $to, true)) {
                    throw new \RuntimeException('boom');
                }

                $this->sent[] = compact('from', 'to', 'subject', 'html', 'replyTo', 'tenantName', 'headers');

                return 'fake-'.count($this->sent);
            }
        };
    }

    protected function verifiedUser(array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    protected function draft(User $user, array $over = []): Broadcast
    {
        return $user->broadcasts()->create(array_merge([
            'from_address' => 'news@example.com',
            'from_name' => 'Example News',
            'subject' => 'Hello',
            'html' => '<p>Hi there</p>',
            'editor_mode' => 'rich',
            'audience_type' => 'all',
        ], $over));
    }

    public function test_fan_out_sends_one_per_contact_with_unsubscribe_headers(): void
    {
        $user = $this->verifiedUser();
        $a = $user->contacts()->create(['email' => 'a@dest.com']);
        $user->contacts()->create(['email' => 'b@dest.com']);
        $broadcast = $this->draft($user);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();

        $broadcast->refresh();
        $this->assertSame('sent', $broadcast->status);
        $this->assertSame(2, $broadcast->total_recipients);
        $this->assertSame(2, $broadcast->sent_count);
        $this->assertNotNull($broadcast->sent_at);
        // Send-now stamps the start, so the superadmin view can time it.
        $this->assertNotNull($broadcast->started_at);
        $this->assertFalse($broadcast->started_at->isAfter($broadcast->sent_at));

        // One SES call and one SendLog per recipient, channel broadcast.
        $this->assertCount(2, $this->fakeSes->sent);
        $this->assertSame(2, SendLog::where('channel', 'broadcast')->where('status', 'accepted')->count());

        // RFC 8058 headers carry the right per-contact token.
        $first = collect($this->fakeSes->sent)->firstWhere('to', ['a@dest.com']);
        $this->assertStringContainsString("/api/unsubscribe/{$a->unsubscribe_token}/one-click", $first['headers']['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $first['headers']['List-Unsubscribe-Post']);

        // Footer + per-recipient unsubscribe link baked into the HTML.
        $this->assertStringContainsString("/unsubscribe/{$a->unsubscribe_token}", $first['html']);
        $this->assertStringContainsString('Unsubscribe', $first['html']);

        // Broadcasts must NOT consume the transactional quota.
        $this->assertSame(0, QuotaCounter::currentDayCount($user));
        $this->assertSame(0, QuotaCounter::currentMonthCount($user));
    }

    public function test_a_segment_audience_is_snapshotted_at_send_time(): void
    {
        $user = $this->verifiedUser();
        $user->contacts()->create(['email' => 'pro@dest.com', 'properties' => ['plan' => 'Pro']]);
        $user->contacts()->create(['email' => 'free@dest.com', 'properties' => ['plan' => 'free']]);
        $user->contacts()->create(['email' => 'none@dest.com']);
        $user->contacts()->create(['email' => 'left@dest.com', 'properties' => ['plan' => 'pro'], 'unsubscribed_at' => now()]);
        $segment = $user->contactSegments()->create(['name' => 'Pro', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'properties.plan', 'op' => 'eq', 'value' => 'PRO']]]]);
        $broadcast = $this->draft($user, ['audience_type' => 'segment', 'segment_id' => $segment->id]);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();

        $broadcast->refresh();
        $this->assertSame('sent', $broadcast->status);
        $this->assertSame(1, $broadcast->total_recipients);
        $this->assertSame([['pro@dest.com']], array_column($this->fakeSes->sent, 'to'));
    }

    public function test_merge_tags_render_per_recipient_in_subject_and_html(): void
    {
        $user = $this->verifiedUser();
        $user->contacts()->create(['email' => 'a@dest.com', 'first_name' => 'Ana <3']);
        $user->contacts()->create(['email' => 'b@dest.com']);
        $broadcast = $this->draft($user, [
            'subject' => 'Hi {{first_name|there}}',
            'html' => '<p>Hello {{ first_name | friend }}, this went to {{email}}.</p>',
        ]);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();

        $this->assertSame('sent', $broadcast->fresh()->status);
        $a = collect($this->fakeSes->sent)->firstWhere('to', ['a@dest.com']);
        $b = collect($this->fakeSes->sent)->firstWhere('to', ['b@dest.com']);
        $this->assertSame('Hi Ana <3', $a['subject'], 'subject is a header: raw');
        $this->assertStringContainsString('Hello Ana &lt;3, this went to a@dest.com.', $a['html'], 'body is HTML: escaped');
        $this->assertSame('Hi there', $b['subject']);
        $this->assertStringContainsString('Hello friend, this went to b@dest.com.', $b['html']);
        $this->assertStringNotContainsString('{{', $a['html'].$b['html'].$a['subject'].$b['subject']);
    }

    public function test_html_mode_placeholder_in_any_spelling_still_omits_the_automatic_footer(): void
    {
        $user = $this->verifiedUser();
        $contact = $user->contacts()->create(['email' => 'a@dest.com']);
        $broadcast = $this->draft($user, [
            'editor_mode' => 'html',
            'html' => '<p>Bye</p><a href="{{ unsubscribe_url }}">unsubscribe</a>',
        ]);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();

        $html = $this->fakeSes->sent[0]['html'];
        $this->assertStringContainsString("/unsubscribe/{$contact->unsubscribe_token}", $html);
        $this->assertStringNotContainsString('You received this email because', $html);
    }

    public function test_unsubscribed_and_suppressed_contacts_are_skipped(): void
    {
        $user = $this->verifiedUser();
        $user->contacts()->create(['email' => 'ok@dest.com']);
        $user->contacts()->create(['email' => 'gone@dest.com', 'unsubscribed_at' => now()]);
        $user->contacts()->create(['email' => 'bounced@dest.com']);
        $user->suppressions()->create(['address' => 'bounced@dest.com', 'reason' => 'bounce']);
        $broadcast = $this->draft($user);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();

        $broadcast->refresh();
        // Unsubscribed contacts never enter the snapshot; suppressed ones are
        // skipped at send time with a rejected log row for visibility.
        $this->assertSame(2, $broadcast->total_recipients);
        $this->assertSame(1, $broadcast->sent_count);
        $this->assertSame(1, $broadcast->skipped_count);
        $this->assertSame('sent', $broadcast->status);
        $this->assertCount(1, $this->fakeSes->sent);
        $this->assertSame(1, $broadcast->recipients()->where('status', 'skipped')->where('error', 'recipient_suppressed')->count());
    }

    public function test_group_audience_dedupes_across_groups(): void
    {
        $user = $this->verifiedUser();
        $fb = $user->contactGroups()->create(['name' => 'FB']);
        $ig = $user->contactGroups()->create(['name' => 'IG']);
        $both = $user->contacts()->create(['email' => 'both@dest.com']);
        $both->groups()->sync([$fb->id, $ig->id]);
        $fbOnly = $user->contacts()->create(['email' => 'fb@dest.com']);
        $fbOnly->groups()->sync([$fb->id]);
        $user->contacts()->create(['email' => 'nogroup@dest.com']);

        $broadcast = $this->draft($user, ['audience_type' => 'groups']);
        $broadcast->groups()->sync([$fb->id, $ig->id]);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();

        // both@ appears in two groups but gets exactly one email; nogroup@ none.
        $this->assertSame(2, $broadcast->fresh()->sent_count);
        $this->assertCount(2, $this->fakeSes->sent);
    }

    public function test_per_recipient_failure_does_not_kill_the_broadcast(): void
    {
        $user = $this->verifiedUser();
        $user->contacts()->create(['email' => 'ok@dest.com']);
        $user->contacts()->create(['email' => 'boom@dest.com']);
        $this->fakeSes->failFor = 'boom@dest.com';
        $broadcast = $this->draft($user);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();

        $broadcast->refresh();
        $this->assertSame('sent', $broadcast->status);
        $this->assertSame(1, $broadcast->sent_count);
        $this->assertSame(1, $broadcast->failed_count);
    }

    public function test_paused_user_aborts_broadcast_mid_run(): void
    {
        $user = $this->verifiedUser();
        $user->contacts()->create(['email' => 'a@dest.com']);
        $broadcast = $this->draft($user);
        // Pause AFTER the send-click validation would have passed.
        $user->forceFill(['is_paused' => true])->save();

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertStatus(403);
        $this->assertSame('draft', $broadcast->fresh()->status);
        $this->assertCount(0, $this->fakeSes->sent);
    }

    public function test_chunk_retry_never_resends(): void
    {
        $user = $this->verifiedUser();
        $user->contacts()->create(['email' => 'a@dest.com']);
        $broadcast = $this->draft($user);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk();
        $this->assertCount(1, $this->fakeSes->sent);

        // Simulate a redundant retry of the chunk job after completion.
        $broadcast->refresh()->forceFill(['status' => 'sending'])->save();
        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        // No pending rows => finalize only; nothing was re-sent.
        $this->assertCount(1, $this->fakeSes->sent);
        $this->assertSame('sent', $broadcast->fresh()->status);
    }

    public function test_a_domain_transferred_mid_send_stops_the_broadcast(): void
    {
        $user = $this->verifiedUser();
        $user->contacts()->create(['email' => 'a@dest.com']);
        $broadcast = $this->draft($user);
        $domain = $user->domains()->first();

        // The state a superadmin transfer leaves behind if it lands between
        // the send-click and the chunk job: a sending broadcast pointing at a
        // domain now owned by someone else.
        $broadcast->forceFill(['status' => 'sending', 'domain_id' => $domain->id])->save();
        $broadcast->recipients()->create(['email' => 'a@dest.com', 'status' => 'pending']);
        $domain->forceFill(['user_id' => User::factory()->create()->id])->save();

        (new SendBroadcastChunk($broadcast->id))->handle(app(SendCore::class));

        $this->assertCount(0, $this->fakeSes->sent);
        $this->assertSame('failed', $broadcast->fresh()->status);
        $this->assertSame(1, $broadcast->recipients()->where('error', 'domain_not_owned')->count());
    }

    public function test_over_contact_cap_blocks_send(): void
    {
        $user = $this->verifiedUser();
        $user->forceFill(['contact_limit' => 1])->save();
        $user->contacts()->create(['email' => 'a@dest.com']);
        // Second contact lands via direct create (simulating a pre-downgrade import).
        $user->contacts()->create(['email' => 'b@dest.com']);
        $broadcast = $this->draft($user);

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'You have 2 contacts but your plan allows 1. Upgrade your marketing plan or remove contacts to send.']);
        $this->assertSame('draft', $broadcast->fresh()->status);
    }

    public function test_empty_audience_and_unverified_domain_are_422(): void
    {
        $user = $this->verifiedUser();
        $broadcast = $this->draft($user);
        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertStatus(422); // no contacts

        $user->contacts()->create(['email' => 'a@dest.com']);
        $other = $this->draft($user, ['from_address' => 'news@unverified.com']);
        $this->postJson("/api/broadcasts/{$other->id}/send")->assertStatus(422);
    }
}
