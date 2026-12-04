<?php

namespace Tests\Feature;

use App\Jobs\ProcessInboundEmail;
use App\Models\ApiKey;
use App\Models\Domain;
use App\Models\InboundEmail;
use App\Models\QuotaCounter;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\AccountPurger;
use App\Services\DnsLookup;
use App\Services\R2Config;
use App\Services\S3Config;
use App\Services\SesClient;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Receiving: SNS -> ProcessInboundEmail -> rows, per-domain management,
 * quota, webhooks, the API and the dashboard endpoints.
 */
class InboundEmailTest extends TestCase
{
    use RefreshDatabase;

    protected string $topic = 'arn:aws:sns:us-east-1:123456789012:sendscape-inbound';

    /** MX hosts the fake DNS answers with, per domain. */
    public array $mx = [];

    /** Identities the fake SES holds in the inbound region: domain => verified. */
    public array $identities = [];

    public array $deletedIdentities = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sns.verify_signature' => false,
            'services.sns.topic_arn' => 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events',
            'services.sns.inbound_topic_arn' => $this->topic,
            'services.ses.inbound.bucket' => 'sendscape-inbound',
            'services.ses.inbound.region' => 'us-east-1',
        ]);
        // S3 is the storage (R2 is optional and off unless a test connects it).
        $sign = fn (string $host) => fn ($path, $expires, $options) => "https://{$host}/{$path}?disposition=".rawurlencode($options['ResponseContentDisposition'] ?? '');
        $s3 = Storage::fake('inbound');
        $s3->buildTemporaryUrlsUsing($sign('s3.test'));
        $this->app->instance('inbound.s3-disk', $s3);
        $r2 = Storage::fake('r2');
        $r2->buildTemporaryUrlsUsing($sign('r2.test'));
        $this->app->instance('inbound.r2-disk', $r2);
        Http::fake();

        $test = $this;
        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(protected $test) {}

            public function mx(string $host): array
            {
                return $this->test->mx[$host] ?? [];
            }

            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->app->instance(SesClient::class, new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function createDomainIdentity(string $domain): array
            {
                $this->test->identities[$domain] ??= false;

                return ['tokens' => ['in1', 'in2', 'in3'], 'status' => 'PENDING'];
            }

            public function getIdentity(string $domain): array
            {
                return ['verified' => $this->test->identities[$domain] ?? false, 'dkim_status' => 'PENDING', 'tokens' => ['in1', 'in2', 'in3'], 'mail_from_domain' => null, 'mail_from_status' => null];
            }

            public function deleteEmailIdentity(string $domain): void
            {
                $this->test->deletedIdentities[] = $domain;
            }
        });
        app(WebhookDispatcher::class)->forget();
    }

    // ------------------------------------------------------------ fixtures

    protected function domainFor(User $user, string $name = 'acme.test', array $attrs = []): Domain
    {
        return Domain::create(array_merge([
            'user_id' => $user->id, 'domain' => $name, 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ], $attrs));
    }

    /** A domain that is already receiving. */
    protected function receiving(User $user, string $name = 'acme.test', array $attrs = []): Domain
    {
        return $this->domainFor($user, $name, array_merge([
            'inbound_enabled' => true, 'inbound_status' => 'verified', 'inbound_identity_verified' => true,
        ], $attrs));
    }

    protected function mime(string $to = 'support@acme.test', string $subject = 'Hello there'): string
    {
        return implode("\r\n", [
            'From: "Jane Doe" <jane@outside.example>',
            "To: {$to}",
            'Cc: other@outside.example',
            'Reply-To: replies@outside.example',
            "Subject: {$subject}",
            'Message-ID: <abc123@outside.example>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="b1"',
            '',
            '--b1',
            'Content-Type: multipart/alternative; boundary="b2"',
            '',
            '--b2',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Plain body',
            '--b2',
            'Content-Type: text/html; charset=utf-8',
            '',
            '<p>HTML body</p>',
            '--b2--',
            '--b1',
            'Content-Type: text/plain; name="notes.txt"',
            'Content-Disposition: attachment; filename="notes.txt"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('attachment bytes'),
            '--b1--',
            '',
        ]);
    }

    /** The SES Received notification, after storing $raw under its key. */
    protected function notification(array $recipients, string $id = 'ses-msg-1', ?string $raw = null, array $receipt = []): array
    {
        $key = "raw/{$id}";
        Storage::disk('inbound')->put($key, $raw ?? $this->mime($recipients[0] ?? 'x@acme.test'));

        return [
            'notificationType' => 'Received',
            'mail' => ['messageId' => $id, 'source' => 'bounce@outside.example', 'destination' => $recipients],
            'receipt' => array_merge([
                // Now, not a fixed date: retention and the 7-day stats are relative.
                'timestamp' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                'recipients' => $recipients,
                'spamVerdict' => ['status' => 'PASS'],
                'virusVerdict' => ['status' => 'PASS'],
                'spfVerdict' => ['status' => 'PASS'],
                'dkimVerdict' => ['status' => 'PASS'],
                'dmarcVerdict' => ['status' => 'PASS'],
                'action' => ['type' => 'S3', 'bucketName' => 'b', 'objectKey' => $key],
            ], $receipt),
        ];
    }

    protected function deliver(array $notification, ?string $topic = null): void
    {
        $this->postJson('/api/webhooks/sns', [
            'Type' => 'Notification',
            'TopicArn' => $topic ?? $this->topic,
            'Message' => json_encode($notification),
        ])->assertOk();
    }

    // ------------------------------------------------------------ ingestion

    public function test_a_received_email_is_parsed_stored_and_counted(): void
    {
        $user = User::factory()->create();
        $domain = $this->receiving($user);

        $this->deliver($this->notification(['support@acme.test']));

        $email = InboundEmail::sole();
        $this->assertSame('received', $email->status);
        $this->assertSame($domain->id, $email->domain_id);
        $this->assertSame('jane@outside.example', $email->from_address);
        $this->assertSame('Jane Doe', $email->from_name);
        $this->assertSame(['support@acme.test'], $email->to);
        $this->assertSame(['other@outside.example'], $email->cc);
        $this->assertSame(['replies@outside.example'], $email->reply_to);
        $this->assertSame('Hello there', $email->subject);
        $this->assertSame('Plain body', trim($email->text_body));
        $this->assertSame('<p>HTML body</p>', trim($email->html_body));
        $this->assertSame('notes.txt', $email->attachments[0]['filename']);
        $this->assertSame(16, $email->attachments[0]['size']);
        $this->assertSame('PASS', $email->dkim_verdict);
        $this->assertSame(1, QuotaCounter::currentMonthCount($user), 'one received message = one unit of the shared quota');

        // Archived under inbound/ - the .eml and each attachment as its own
        // object - and the raw/ landing key emptied.
        $this->assertSame('s3', $email->storage);
        $this->assertSame('inbound/ses-msg-1/message.eml', $email->storage_key);
        Storage::disk('inbound')->assertExists('inbound/ses-msg-1/message.eml');
        $this->assertSame('attachment bytes', Storage::disk('inbound')->get('inbound/ses-msg-1/attachments/0'));
        Storage::disk('inbound')->assertMissing('raw/ses-msg-1');
    }

    public function test_mail_for_nobodys_domain_is_deleted_and_leaves_no_row(): void
    {
        $this->domainFor(User::factory()->create(), 'acme.test'); // receiving is off

        $this->deliver($this->notification(['someone@acme.test']));

        $this->assertSame(0, InboundEmail::count());
        Storage::disk('inbound')->assertMissing('raw/ses-msg-1');
    }

    public function test_received_notifications_are_only_accepted_from_the_inbound_topic(): void
    {
        Queue::fake();
        $this->receiving(User::factory()->create());

        $this->deliver($this->notification(['support@acme.test']), 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events');
        Queue::assertNothingPushed();

        $this->postJson('/api/webhooks/sns', [
            'Type' => 'Notification', 'TopicArn' => 'arn:aws:sns:us-east-1:999:attacker', 'Message' => '{}',
        ])->assertForbidden();

        $this->deliver($this->notification(['support@acme.test']));
        Queue::assertPushed(ProcessInboundEmail::class, 1);
    }

    public function test_an_sns_redelivery_is_stored_and_counted_once(): void
    {
        $user = User::factory()->create();
        $this->receiving($user);
        $n = $this->notification(['support@acme.test']);

        $this->deliver($n);
        $this->deliver($n);

        $this->assertSame(1, InboundEmail::count());
        $this->assertSame(1, QuotaCounter::currentMonthCount($user));
    }

    public function test_a_virus_is_dropped_with_no_content_kept(): void
    {
        $this->receiving(User::factory()->create());

        $this->deliver($this->notification(['support@acme.test'], receipt: ['virusVerdict' => ['status' => 'FAIL']]));

        $email = InboundEmail::sole();
        $this->assertSame('dropped', $email->status);
        $this->assertSame('virus', $email->drop_reason);
        $this->assertNull($email->text_body);
        $this->assertNull($email->storage_key);
        Storage::disk('inbound')->assertMissing('raw/ses-msg-1');
        Storage::disk('inbound')->assertMissing('inbound/ses-msg-1/message.eml');
    }

    public function test_over_quota_mail_is_dropped(): void
    {
        $user = User::factory()->create(['daily_limit' => 1, 'monthly_limit' => 100]);
        $this->receiving($user);

        $this->deliver($this->notification(['support@acme.test'], 'm1'));
        $this->deliver($this->notification(['support@acme.test'], 'm2'));

        $this->assertSame('received', InboundEmail::where('ses_message_id', 'm1')->value('status'));
        $dropped = InboundEmail::where('ses_message_id', 'm2')->first();
        $this->assertSame('dropped', $dropped->status);
        $this->assertSame('quota_exceeded', $dropped->drop_reason);
        $this->assertNull($dropped->html_body);
        Storage::disk('inbound')->assertMissing('raw/m2');
        Storage::disk('inbound')->assertMissing('inbound/m2/message.eml');
    }

    // ------------------------------------------------------------ per domain

    public function test_one_message_to_two_domains_is_two_rows_each_under_its_own_rules(): void
    {
        $user = User::factory()->create();
        $a = $this->receiving($user, 'acme.test');
        $b = $this->receiving($user, 'beta.test', ['inbound_mode' => 'addresses', 'inbound_addresses' => ['billing']]);

        $this->deliver($this->notification(['support@acme.test', 'support@beta.test']));

        $this->assertSame('received', InboundEmail::where('domain_id', $a->id)->value('status'));
        $this->assertSame('address_not_accepted', InboundEmail::where('domain_id', $b->id)->value('drop_reason'));
        Storage::disk('inbound')->assertExists('inbound/ses-msg-1/message.eml');
    }

    public function test_addresses_mode_accepts_listed_and_wildcard_addresses_only(): void
    {
        $domain = $this->receiving(User::factory()->create(), 'acme.test', [
            'inbound_mode' => 'addresses', 'inbound_addresses' => ['support', '*+orders'],
        ]);

        $this->assertTrue($domain->acceptsInboundAddress('support@acme.test'));
        $this->assertTrue($domain->acceptsInboundAddress('shop+orders@acme.test'));
        $this->assertFalse($domain->acceptsInboundAddress('sales@acme.test'));
        $this->assertFalse($domain->acceptsInboundAddress('supportx@acme.test'));
    }

    public function test_a_domain_can_pick_which_endpoints_hear_its_mail(): void
    {
        $user = User::factory()->create();
        [$first] = WebhookEndpoint::mint($user, 'https://hooks.example.com/a', ['email.received']);
        [$second] = WebhookEndpoint::mint($user, 'https://hooks.example.com/b', ['email.received']);
        WebhookEndpoint::mint($user, 'https://hooks.example.com/c', ['email.sent']);
        $this->receiving($user, 'acme.test', ['inbound_endpoint_ids' => [$second->id]]);
        $this->receiving($user, 'beta.test');
        app(WebhookDispatcher::class)->forget();

        $this->deliver($this->notification(['hi@acme.test'], 'm1'));
        $this->assertSame([$second->id], WebhookDelivery::pluck('endpoint_id')->all());

        $this->deliver($this->notification(['hi@beta.test'], 'm2'));
        $this->assertEqualsCanonicalizing([$second->id, $first->id, $second->id], WebhookDelivery::pluck('endpoint_id')->all());

        $payload = WebhookDelivery::first()->payload;
        $this->assertSame('email.received', $payload['type']);
        $this->assertSame('acme.test', $payload['data']['domain']);
        $this->assertSame('Hello there', $payload['data']['subject']);
        $this->assertNull(WebhookDelivery::first()->send_log_id);
    }

    public function test_enabling_creates_the_inbound_identity_and_waits_for_the_mx(): void
    {
        $user = User::factory()->create();
        $domain = $this->domainFor($user);
        Sanctum::actingAs($user);
        $this->mx['acme.test'] = ['aspmx.l.google.com'];

        $res = $this->patchJson("/api/domains/{$domain->id}/inbound", ['enabled' => true])->assertOk();
        $res->assertJsonPath('data.inbound.enabled', true)
            ->assertJsonPath('data.inbound.status', 'pending')
            ->assertJsonPath('data.inbound.foreign_mx', ['aspmx.l.google.com'])
            ->assertJsonPath('data.inbound.records.0.type', 'MX')
            ->assertJsonPath('data.inbound.records.0.name', 'acme.test')
            ->assertJsonPath('data.inbound.records.0.value', 'inbound-smtp.us-east-1.amazonaws.com')
            ->assertJsonPath('data.inbound.records.1.name', 'in1._domainkey.acme.test');
        $this->assertArrayHasKey('acme.test', $this->identities);

        // DNS switched over and the inbound identity verified.
        $this->mx['acme.test'] = ['inbound-smtp.us-east-1.amazonaws.com'];
        $this->identities['acme.test'] = true;
        $this->postJson("/api/domains/{$domain->id}/inbound/check")->assertOk()
            ->assertJsonPath('data.inbound.status', 'verified')
            ->assertJsonPath('data.inbound.foreign_mx', []);
    }

    public function test_a_domain_sending_from_the_inbound_region_needs_no_second_identity(): void
    {
        $user = User::factory()->create();
        $domain = $this->domainFor($user, 'acme.test', ['region' => 'us-east-1']);
        $this->mx['acme.test'] = ['inbound-smtp.us-east-1.amazonaws.com'];
        Sanctum::actingAs($user);

        $this->patchJson("/api/domains/{$domain->id}/inbound", ['enabled' => true])->assertOk()
            ->assertJsonPath('data.inbound.status', 'verified')
            ->assertJsonCount(1, 'data.inbound.records');
        $this->assertSame([], $this->identities);
    }

    public function test_receiving_needs_a_verified_domain_and_one_owner_per_name(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $pending = $this->domainFor($user, 'pending.test', ['verification_status' => 'pending']);
        $this->patchJson("/api/domains/{$pending->id}/inbound", ['enabled' => true])
            ->assertStatus(422)->assertJsonPath('error', 'domain_not_verified');

        // Only one verified row per name can exist (partial unique index), so
        // the claim guard backs up a row that kept receiving after it lost
        // its verified slot.
        $this->receiving(User::factory()->create(), 'shared.test', ['verification_status' => 'pending']);
        $mine = $this->domainFor($user, 'shared.test');
        $this->patchJson("/api/domains/{$mine->id}/inbound", ['enabled' => true])
            ->assertStatus(409)->assertJsonPath('error', 'inbound_claimed');
    }

    public function test_settings_are_validated_per_domain(): void
    {
        $user = User::factory()->create();
        $domain = $this->receiving($user);
        $other = $this->receiving($user, 'beta.test');
        [$endpoint] = WebhookEndpoint::mint($user, 'https://hooks.example.com/a', ['email.received']);
        [$foreign] = WebhookEndpoint::mint(User::factory()->create(), 'https://hooks.example.com/x', ['email.received']);
        Sanctum::actingAs($user);

        $this->patchJson("/api/domains/{$domain->id}/inbound", ['mode' => 'addresses'])->assertStatus(422);
        $this->patchJson("/api/domains/{$domain->id}/inbound", ['mode' => 'addresses', 'addresses' => ['x@elsewhere.test']])->assertStatus(422);
        $this->patchJson("/api/domains/{$domain->id}/inbound", ['endpoint_ids' => [$foreign->id]])->assertStatus(422);

        $this->patchJson("/api/domains/{$domain->id}/inbound", [
            'mode' => 'addresses', 'addresses' => ['Support@acme.test', 'billing', 'support'], 'endpoint_ids' => [$endpoint->id],
        ])->assertOk()
            ->assertJsonPath('data.inbound.mode', 'addresses')
            ->assertJsonPath('data.inbound.addresses', ['support', 'billing'])
            ->assertJsonPath('data.inbound.endpoint_ids', [$endpoint->id]);

        $this->assertSame('catch_all', $other->fresh()->inbound_mode, 'another domain is untouched');
    }

    public function test_disabling_or_removing_one_domain_leaves_the_others_receiving(): void
    {
        $user = User::factory()->create();
        $a = $this->receiving($user, 'acme.test');
        $b = $this->receiving($user, 'beta.test');
        $c = $this->receiving($user, 'gamma.test');
        Sanctum::actingAs($user);

        $this->patchJson("/api/domains/{$a->id}/inbound", ['enabled' => false])->assertOk()->assertJsonPath('data.inbound.status', 'off');
        $this->assertContains('acme.test', $this->deletedIdentities);
        $this->deleteJson("/api/domains/{$c->id}")->assertOk();

        $this->deliver($this->notification(['x@acme.test', 'x@beta.test', 'x@gamma.test']));

        $this->assertSame([$b->id], InboundEmail::pluck('domain_id')->all());
        $this->assertTrue($b->fresh()->isReceiving());
    }

    public function test_domains_poll_picks_up_a_pending_mx(): void
    {
        $domain = $this->domainFor(User::factory()->create(), 'acme.test', [
            'inbound_enabled' => true, 'inbound_status' => 'pending', 'inbound_identity_verified' => false,
        ]);
        $this->identities['acme.test'] = true;
        $this->mx['acme.test'] = ['inbound-smtp.us-east-1.amazonaws.com'];

        Artisan::call('domains:poll');

        $this->assertTrue($domain->fresh()->isReceiving());
    }

    // ------------------------------------------------------------ reading

    public function test_the_api_lists_shows_and_serves_attachments_scoped_to_the_key(): void
    {
        $user = User::factory()->create();
        $a = $this->receiving($user, 'acme.test');
        $b = $this->receiving($user, 'beta.test');
        $this->deliver($this->notification(['hi@acme.test'], 'm1'));
        $this->deliver($this->notification(['hi@beta.test'], 'm2'));
        [, $full] = ApiKey::mint($user, 'full');
        [$boundKey, $bound] = ApiKey::mint($user, 'bound');
        $boundKey->forceFill(['domain_id' => $b->id])->save();

        $list = $this->withToken($full)->getJson('/v1/emails/receiving')->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->assertNull($list->json('data.0.text'), 'the list carries no bodies');
        $this->withToken($full)->getJson('/v1/emails/receiving?domain=acme.test')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($full)->getJson('/v1/emails/receiving?to=hi@beta.test')->assertOk()->assertJsonCount(1, 'data');

        $id = InboundEmail::where('domain_id', $a->id)->value('id');
        $this->withToken($full)->getJson("/v1/emails/receiving/{$id}")->assertOk()
            ->assertJsonPath('subject', 'Hello there')
            ->assertJsonPath('attachments.0.filename', 'notes.txt')
            ->assertJsonMissingPath('storage_key')
            ->assertJsonPath('raw_download_url', fn ($url) => str_starts_with($url, 'https://s3.test/inbound/m1/message.eml'))
            ->assertJsonPath('attachments.0.download_url', fn ($url) => str_starts_with($url, 'https://s3.test/inbound/m1/attachments/0')
                && str_contains(rawurldecode($url), 'filename="notes.txt"'));
        // Straight to storage: a redirect, never the bytes through us.
        $location = $this->withToken($full)->get("/v1/emails/receiving/{$id}/attachments/0")
            ->assertRedirect()
            ->headers->get('Location');
        $this->assertStringStartsWith('https://s3.test/inbound/m1/attachments/0', $location);
        $this->withToken($full)->get("/v1/emails/receiving/{$id}/attachments/5")->assertNotFound();

        // A key bound to beta.test sees only beta.test's mail.
        $this->withToken($bound)->getJson('/v1/emails/receiving')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($bound)->getJson("/v1/emails/receiving/{$id}")->assertNotFound();

        $this->flushHeaders();
        $stranger = ApiKey::mint(User::factory()->create(), 'other')[1];
        $this->withToken($stranger)->getJson("/v1/emails/receiving/{$id}")->assertNotFound();
    }

    public function test_the_dashboard_lists_filters_and_downloads_the_original(): void
    {
        $user = User::factory()->create();
        $this->receiving($user, 'acme.test');
        $this->receiving($user, 'beta.test');
        $this->deliver($this->notification(['hi@acme.test'], 'm1'));
        $this->deliver($this->notification(['hi@beta.test'], 'm2', $this->mime('hi@beta.test', 'Invoice 42')));
        Sanctum::actingAs($user);

        $this->getJson('/api/received-emails')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/received-emails?domain=beta.test')->assertOk()->assertJsonPath('data.0.subject', 'Invoice 42');
        $this->getJson('/api/received-emails?search=invoice')->assertOk()->assertJsonPath('total', 1);

        $email = InboundEmail::where('ses_message_id', 'm1')->first();
        $this->getJson("/api/received-emails/{$email->id}")->assertOk()->assertJsonPath('data.html', '<p>HTML body</p>');
        $this->getJson("/api/received-emails/{$email->id}")
            ->assertJsonPath('data.raw_download_url', fn ($url) => str_starts_with($url, 'https://s3.test/inbound/m1/message.eml'))
            ->assertJsonPath('data.attachments.0.download_url', fn ($url) => str_starts_with($url, 'https://s3.test/'));

        $stats = $this->getJson("/api/domains/{$email->domain_id}/inbound/stats")->assertOk();
        $stats->assertJsonPath('data.last_7_days.received', 1);
    }

    public function test_prune_removes_old_rows_and_their_raw_objects(): void
    {
        $user = User::factory()->create();
        $this->receiving($user);
        $this->deliver($this->notification(['hi@acme.test'], 'old'));
        $this->deliver($this->notification(['hi@acme.test'], 'new'));
        InboundEmail::where('ses_message_id', 'old')->update(['received_at' => now()->subDays(200)]);

        Artisan::call('logs:prune');

        $this->assertSame(['new'], InboundEmail::pluck('ses_message_id')->all());
        Storage::disk('inbound')->assertMissing('inbound/old/message.eml');
        Storage::disk('inbound')->assertMissing('inbound/old/attachments/0');
        Storage::disk('inbound')->assertExists('inbound/new/message.eml');
    }

    public function test_purging_an_account_removes_its_received_mail_and_raw_objects(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->receiving($user, 'acme.test');
        $this->receiving($other, 'beta.test');
        // One message to both accounts: the shared raw object must survive.
        $this->deliver($this->notification(['x@acme.test', 'x@beta.test'], 'shared'));
        $this->deliver($this->notification(['x@acme.test'], 'mine'));

        app(AccountPurger::class)->purge($user);

        $this->assertSame(0, InboundEmail::where('user_id', $user->id)->count());
        $this->assertSame(1, InboundEmail::where('user_id', $other->id)->count());
        Storage::disk('inbound')->assertMissing('inbound/mine/message.eml');
        Storage::disk('inbound')->assertExists('inbound/shared/message.eml');
    }

    public function test_a_redelivery_after_the_landing_object_is_gone_is_a_no_op(): void
    {
        $user = User::factory()->create();
        $this->receiving($user);
        $n = $this->notification(['support@acme.test']);

        $this->deliver($n);
        Storage::disk('inbound')->assertMissing('raw/ses-msg-1');
        $this->deliver($n);

        $this->assertSame(1, InboundEmail::count());
        $this->assertSame('s3', InboundEmail::sole()->storage);
    }

    public function test_the_webhook_carries_direct_download_links(): void
    {
        $user = User::factory()->create();
        WebhookEndpoint::mint($user, 'https://hooks.example.com/a', ['email.received']);
        $this->receiving($user);
        app(WebhookDispatcher::class)->forget();

        $this->deliver($this->notification(['hi@acme.test'], 'm1'));

        $data = WebhookDelivery::sole()->payload['data'];
        $this->assertStringStartsWith('https://s3.test/inbound/m1/attachments/0', $data['attachments'][0]['download_url']);
        $this->assertStringStartsWith('https://s3.test/inbound/m1/message.eml', $data['raw_download_url']);
    }

    public function test_with_r2_connected_mail_is_archived_to_r2(): void
    {
        config([
            'services.r2.account_id' => str_repeat('a', 32),
            'services.r2.access_key_id' => 'key',
            'services.r2.secret_access_key' => 'secret',
            'services.r2.bucket' => 'sendscape-inbound',
        ]);
        $user = User::factory()->create();
        $this->receiving($user);
        $this->deliver($this->notification(['hi@acme.test'], 'm1'));

        $email = InboundEmail::sole();
        $this->assertSame('r2', $email->storage);
        Storage::disk('r2')->assertExists('inbound/m1/message.eml');
        $this->assertSame('attachment bytes', Storage::disk('r2')->get('inbound/m1/attachments/0'));
        Storage::disk('inbound')->assertMissing('raw/m1');
        Storage::disk('inbound')->assertMissing('inbound/m1/message.eml');

        [, $key] = ApiKey::mint($user, 'full');
        $this->withToken($key)->getJson("/v1/emails/receiving/{$email->id}")
            ->assertJsonPath('attachments.0.download_url', fn ($url) => str_starts_with($url, 'https://r2.test/inbound/m1/attachments/0'));
    }

    public function test_a_message_left_on_its_landing_key_still_serves_attachments(): void
    {
        $user = User::factory()->create();
        $domain = $this->receiving($user);
        Storage::disk('inbound')->put('raw/stuck', $this->mime());
        $email = InboundEmail::create([
            'user_id' => $user->id, 'domain_id' => $domain->id, 'domain' => 'acme.test', 'ses_message_id' => 'stuck',
            'status' => 'received', 'to' => [], 'recipients' => ['support@acme.test'], 'received_at' => now(),
            'attachments' => [['filename' => 'notes.txt', 'content_type' => 'text/plain', 'size' => 16]],
            'storage' => 's3', 'storage_key' => 'raw/stuck',
        ]);

        [, $key] = ApiKey::mint($user, 'full');
        $this->withToken($key)->getJson("/v1/emails/receiving/{$email->id}")->assertJsonPath('attachments.0.download_url', null);
        $download = $this->withToken($key)->get("/v1/emails/receiving/{$email->id}/attachments/0")->assertOk();
        $this->assertSame('attachment bytes', $download->streamedContent());
    }

    public function test_superadmin_connects_r2_after_a_live_write_check(): void
    {
        config(['services.r2.account_id' => null, 'services.r2.access_key_id' => null, 'services.r2.secret_access_key' => null, 'services.r2.bucket' => null]);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->getJson('/api/superadmin/integrations')->assertOk()->assertJsonPath('data.r2.configured', false);

        $this->patchJson('/api/superadmin/integrations/r2', ['enabled' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['enabled']);
        $this->patchJson('/api/superadmin/integrations/r2', ['account_id' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors(['account_id']);

        $this->patchJson('/api/superadmin/integrations/r2', [
            'account_id' => str_repeat('b', 32), 'access_key_id' => 'AKID', 'secret_access_key' => 'shh', 'bucket' => 'sendscape-mail', 'enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.r2.enabled', true)
            ->assertJsonPath('data.r2.configured', true)
            ->assertJsonPath('data.r2.bucket', 'sendscape-mail')
            ->assertJsonPath('data.r2.has_secret_access_key', true)
            ->assertJsonMissingPath('data.r2.secret_access_key');

        Storage::disk('r2')->assertMissing('sendscape-connection-check');
        $this->assertTrue(app(R2Config::class)->available());
    }

    public function test_superadmin_sets_up_s3_after_a_live_write_check(): void
    {
        config(['services.ses.inbound.bucket' => null, 'services.sns.inbound_topic_arn' => null]);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->getJson('/api/superadmin/integrations')->assertOk()
            ->assertJsonPath('data.s3.configured', false)
            ->assertJsonPath('data.s3.region', 'us-east-1');

        $this->patchJson('/api/superadmin/integrations/s3', ['topic_arn' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors(['topic_arn']);
        // Half a key pair is refused and nothing is kept.
        $this->patchJson('/api/superadmin/integrations/s3', ['bucket' => 'sendscape-mail', 'access_key_id' => 'AKID'])
            ->assertStatus(422)->assertJsonValidationErrors(['access_key_id']);
        $this->assertNull(Setting::get('s3.bucket'));

        $this->patchJson('/api/superadmin/integrations/s3', [
            'bucket' => 'sendscape-mail',
            'topic_arn' => 'arn:aws:sns:us-east-1:123456789012:sendscape-inbound',
            'access_key_id' => 'AKID', 'secret_access_key' => 'shh',
        ])->assertOk()
            ->assertJsonPath('data.s3.configured', true)
            ->assertJsonPath('data.s3.bucket', 'sendscape-mail')
            ->assertJsonPath('data.s3.has_own_keys', true)
            ->assertJsonPath('data.s3.source', 'database')
            ->assertJsonMissingPath('data.s3.secret_access_key');

        Storage::disk('inbound')->assertMissing('inbound/sendscape-connection-check');
        $this->assertSame('arn:aws:sns:us-east-1:123456789012:sendscape-inbound', app(S3Config::class)->topicArn());
        $this->assertSame('sendscape-mail', app(S3Config::class)->diskConfig()['bucket']);

        $this->patchJson('/api/superadmin/integrations/s3', ['clear_keys' => true])->assertOk()
            ->assertJsonPath('data.s3.has_own_keys', false);
    }

    public function test_received_email_is_a_subscribable_event(): void
    {
        $this->assertContains('email.received', WebhookEndpoint::EVENTS);
    }
}
