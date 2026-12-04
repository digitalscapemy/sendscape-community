<?php

namespace Tests\Feature;

use App\Mail\Transport\Capability;
use App\Mail\Transport\DkimSigner;
use App\Mail\Transport\IdentityNotFound;
use App\Mail\Transport\MailTransport;
use App\Mail\Transport\SmtpTransport;
use App\Models\Domain;
use App\Models\TransportIdentity;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\DomainManager;
use App\Services\InboundDomains;
use App\Services\SendCore;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\RecordingSymfonyTransport;
use Tests\TestCase;

class SmtpTransportTest extends TestCase
{
    use RefreshDatabase;

    protected RecordingSymfonyTransport $relay;

    /** TXT answers the fake DNS gives, by host. */
    public array $txt = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail_transport.driver' => 'smtp',
            'mail_transport.smtp.dkim_bits' => 1024,
            'mail_transport.smtp.spf' => 'include:spf.relay.test',
        ]);

        $test = $this;
        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(protected SmtpTransportTest $test) {}

            public function txt(string $host): array
            {
                return $this->test->txt[$host] ?? [];
            }
        });

        $this->relay = new RecordingSymfonyTransport;
        $this->app->bind(SmtpTransport::class, fn ($app) => new SmtpTransport(
            $app->make(DnsLookup::class),
            config('mail_transport.smtp'),
            $this->relay,
        ));
    }

    protected function transport(): SmtpTransport
    {
        return $this->app->make(MailTransport::class);
    }

    protected function publish(string $domain): void
    {
        $identity = SmtpTransport::identity($domain);
        $this->txt[$identity->dkimHost()] = [$identity->dkimRecord()];
    }

    public function test_the_binding_follows_the_configured_driver(): void
    {
        $this->assertInstanceOf(SmtpTransport::class, $this->app->make(MailTransport::class));
        $this->assertFalse($this->transport()->supports(Capability::TENANTS));

        config(['mail_transport.driver' => 'ses']);
        $this->assertInstanceOf(SesClient::class, $this->app->make(MailTransport::class));
    }

    public function test_identity_is_created_once_and_verifies_from_its_dkim_record(): void
    {
        $transport = $this->transport();

        $this->assertSame(['tokens' => [], 'status' => 'PENDING'], $transport->createDomainIdentity('Example.com'));
        $transport->createDomainIdentity('example.com');
        $this->assertSame(1, TransportIdentity::count());

        $this->assertFalse($transport->getIdentity('example.com')['verified']);

        $this->publish('example.com');
        $status = $transport->getIdentity('example.com');
        $this->assertTrue($status['verified']);
        $this->assertSame('SUCCESS', $status['dkim_status']);
        $this->assertNotNull(SmtpTransport::identity('example.com')->dkim_verified_at);

        // A removed record un-verifies the identity.
        $this->txt = [];
        $this->assertFalse($transport->getIdentity('example.com')['verified']);
        $this->assertNull(SmtpTransport::identity('example.com')->dkim_verified_at);
    }

    public function test_a_wrong_key_in_dns_does_not_verify(): void
    {
        $this->transport()->createDomainIdentity('example.com');
        $identity = SmtpTransport::identity('example.com');
        [, $otherPublic] = DkimSigner::generateKeyPair(1024);
        $this->txt[$identity->dkimHost()] = ['v=DKIM1; k=rsa; p='.$otherPublic];

        $this->assertFalse($this->transport()->getIdentity('example.com')['verified']);
    }

    public function test_missing_identity_throws_and_delete_removes_it(): void
    {
        $this->transport()->createDomainIdentity('example.com');
        $this->transport()->deleteEmailIdentity('example.com');

        $this->expectException(IdentityNotFound::class);
        $this->transport()->getIdentity('example.com');
    }

    public function test_send_email_renders_signs_and_keeps_bcc_off_the_headers(): void
    {
        $this->transport()->createDomainIdentity('example.com');

        $id = $this->transport()->sendEmail(
            'Ann <hello@example.com>', ['to@dest.test'], 'Hi there', '<p>Hi</p>', 'Hi', null, null,
            ['List-Unsubscribe' => '<https://u.test/x>'],
            [
                'cc' => ['cc@dest.test'],
                'bcc' => ['hidden@dest.test'],
                'reply_to' => ['reply@example.com'],
                'headers' => ['X-Campaign' => 'oct', 'list-unsubscribe' => '<https://evil.test>'],
                'attachments' => [['content' => 'hello file', 'filename' => 'a.txt', 'content_type' => 'text/plain']],
            ],
        );

        $sent = $this->relay->last();
        $this->assertStringEndsWith('@example.com', $id);
        $this->assertSame('hello@example.com', $sent['sender']);
        $this->assertSame(['to@dest.test', 'cc@dest.test', 'hidden@dest.test'], $sent['recipients']);

        $message = $sent['message'];
        $this->assertStringStartsWith('DKIM-Signature: v=1; a=rsa-sha256; c=relaxed/relaxed; d=example.com; s=sendscape;', $message);
        $this->assertStringContainsString("Message-ID: <{$id}>", $message);
        $this->assertStringContainsString('Cc: cc@dest.test', $message);
        $this->assertStringNotContainsString('hidden@dest.test', $message);
        $this->assertStringContainsString('Reply-To: reply@example.com', $message);
        $this->assertStringContainsString('X-Campaign: oct', $message);
        // The system header wins over the customer's same-named one.
        $this->assertStringContainsString('List-Unsubscribe: <https://u.test/x>', $message);
        $this->assertStringNotContainsString('evil.test', $message);
        $this->assertStringContainsString('filename=a.txt', $message);
    }

    public function test_send_raw_keeps_the_message_and_adds_a_message_id_when_missing(): void
    {
        $raw = "From: hello@example.com\nTo: to@dest.test\nSubject: Raw\n\nBody\n";

        $id = $this->transport()->sendRaw($raw, ['to@dest.test', 'other@dest.test']);

        $sent = $this->relay->last();
        $this->assertSame(['to@dest.test', 'other@dest.test'], $sent['recipients']);
        $this->assertStringStartsWith("Message-ID: <{$id}>\r\n", $sent['message']);
        // No identity yet: nothing to sign with.
        $this->assertStringNotContainsString('DKIM-Signature', $sent['message']);

        $withId = "Message-ID: <given@example.com>\r\nFrom: hello@example.com\r\n\r\nBody";
        $this->assertSame('given@example.com', $this->transport()->sendRaw($withId, ['to@dest.test']));
    }

    public function test_signing_can_be_left_to_the_relay(): void
    {
        config(['mail_transport.smtp.dkim_sign' => false]);
        $this->transport()->createDomainIdentity('example.com');

        $this->transport()->sendRaw("From: hello@example.com\r\n\r\nBody", ['to@dest.test']);

        $this->assertStringNotContainsString('DKIM-Signature', $this->relay->last()['message']);
    }

    public function test_return_path_override_sets_the_envelope_sender(): void
    {
        config(['mail_transport.smtp.return_path' => 'bounces@relay.test']);

        $this->transport()->sendRaw("From: hello@example.com\r\n\r\nBody", ['to@dest.test']);

        $this->assertSame('bounces@relay.test', $this->relay->last()['sender']);
    }

    public function test_domain_lifecycle_on_the_smtp_driver(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $manager = $this->app->make(DomainManager::class);

        $domain = $manager->create($owner, 'example.com');

        $this->assertNull($domain->mail_from_domain);
        $this->assertNull($domain->ses_tenant_at);
        $records = $domain->dnsRecords();
        $this->assertSame('TXT', $records[0]['type']);
        $this->assertSame('sendscape._domainkey.example.com', $records[0]['name']);
        $this->assertStringStartsWith('v=DKIM1; k=rsa; p=', $records[0]['value']);
        $this->assertSame(['name' => 'example.com', 'type' => 'TXT', 'value' => 'v=spf1 include:spf.relay.test ~all'], $records[1]);

        $domain = $manager->verify($domain, $owner);
        $this->assertSame('pending', $domain->verification_status);
        $this->assertSame('pending', $domain->mail_from_status);

        $this->publish('example.com');
        $domain = $manager->verify($domain, $owner);
        $this->assertSame('verified', $domain->verification_status);
        $this->assertTrue((bool) $domain->sending_enabled);
        $this->assertSame('success', $domain->mail_from_status);

        $manager->remove($domain, $owner);
        $this->assertNull(SmtpTransport::identity('example.com'));
    }

    public function test_send_core_delivers_through_the_relay_signed(): void
    {
        $user = User::factory()->create();
        $this->transport()->createDomainIdentity('example.com');
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        $log = $this->app->make(SendCore::class)->send($user, [
            'from' => 'hello@example.com',
            'to' => ['user@dest.test'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ]);

        $this->assertSame('accepted', $log->status);
        $this->assertStringEndsWith('@example.com', $log->ses_message_id);
        $this->assertStringStartsWith('DKIM-Signature:', $this->relay->last()['message']);
    }

    public function test_receiving_is_refused_on_the_smtp_driver(): void
    {
        $owner = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $owner->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        $this->expectExceptionMessage('Receiving is not available');
        $this->app->make(InboundDomains::class)->enable($domain);
    }
}
