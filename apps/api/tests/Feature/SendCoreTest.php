<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SendCoreTest extends TestCase
{
    use RefreshDatabase;

    protected SendCore $core;

    protected SesClient $fakeSes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSes = $this->fakeSes();
        $this->core = new SendCore($this->fakeSes);
    }

    /** A fake SES client so the pipeline runs without AWS. */
    protected function fakeSes(): SesClient
    {
        return new class extends SesClient
        {
            public ?string $sentFrom = null;

            /** The To list and the $options array from the last sendEmail call. */
            public array $sentTo = [];

            public array $sentOptions = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sentFrom = $from;
                $this->sentTo = $to;
                $this->sentOptions = $options;

                return 'fake-message-id';
            }

            /** Envelope lists handed to sendRaw, in order. */
            public array $rawRecipients = [];

            public array $rawOptions = [];

            public function sendRaw(string $rawMessage, array $recipients, ?string $tenantName = null, array $options = []): string
            {
                $this->rawRecipients[] = $recipients;
                $this->rawOptions = $options;

                return 'fake-raw-message-id';
            }
        };
    }

    /** The From: value the fake SES received on the last sendEmail call. */
    protected function sentFrom(): ?string
    {
        return $this->fakeSes->sentFrom;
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

        return $user;
    }

    protected function payload(array $over = []): array
    {
        return array_merge([
            'from' => 'hello@example.com',
            'to' => ['user@dest.com'],
            'subject' => 'Hi',
            'html' => '<p>Hi</p>',
        ], $over);
    }

    public function test_sends_for_verified_domain_and_counts(): void
    {
        $user = $this->verifiedUser();

        $log = $this->core->send($user, $this->payload());

        $this->assertSame('accepted', $log->status);
        $this->assertSame('fake-message-id', $log->ses_message_id);
        $this->assertSame(1, QuotaCounter::currentDayCount($user));
        $this->assertSame(1, QuotaCounter::currentMonthCount($user));
    }

    public function test_rejects_paused_user(): void
    {
        $user = $this->verifiedUser(['is_paused' => true]);

        $this->expectException(SendRejected::class);
        $this->core->send($user, $this->payload());
    }

    public function test_rejects_unverified_domain(): void
    {
        $user = User::factory()->create();

        $this->expectException(SendRejected::class);
        $this->core->send($user, $this->payload());
    }

    public function test_rejects_suppressed_recipient(): void
    {
        $user = $this->verifiedUser();
        Suppression::create(['user_id' => $user->id, 'address' => 'user@dest.com', 'reason' => 'bounce']);

        $this->expectException(SendRejected::class);
        $this->core->send($user, $this->payload());
    }

    public function test_enforces_daily_quota(): void
    {
        $user = $this->verifiedUser(['daily_limit' => 2]);

        $this->core->send($user, $this->payload());
        $this->core->send($user, $this->payload());

        $this->expectException(SendRejected::class);
        $this->core->send($user, $this->payload());
    }

    public function test_rejects_more_than_the_recipient_cap(): void
    {
        $user = $this->verifiedUser();
        $recipients = array_map(fn ($i) => "user{$i}@dest.com", range(1, SendCore::MAX_RECIPIENTS_PER_MESSAGE + 1));

        try {
            $this->core->send($user, $this->payload(['to' => $recipients]));
            $this->fail('expected SendRejected for too many recipients');
        } catch (SendRejected $e) {
            $this->assertSame('too_many_recipients', $e->reason);
        }
    }

    public function test_accepts_exactly_the_recipient_cap(): void
    {
        $user = $this->verifiedUser();
        $recipients = array_map(fn ($i) => "user{$i}@dest.com", range(1, SendCore::MAX_RECIPIENTS_PER_MESSAGE));

        $log = $this->core->send($user, $this->payload(['to' => $recipients]));
        $this->assertSame('accepted', $log->status);
    }

    public function test_raw_send_is_rejected_when_mime_from_is_an_unverified_domain(): void
    {
        // Envelope from is a verified domain, but the DKIM-signed From: header
        // inside the raw message is a domain this user does not own.
        $user = $this->verifiedUser();
        $raw = "From: ceo@othertenant.com\r\nSubject: Hi\r\n\r\nBody";

        $this->expectException(SendRejected::class);
        $this->core->send($user, [
            'from' => 'hello@example.com',
            'to' => ['user@dest.com'],
            'raw' => $raw,
        ]);
    }

    public function test_raw_send_is_accepted_when_mime_from_is_verified(): void
    {
        $user = $this->verifiedUser();
        $raw = "From: Hello <hello@example.com>\r\nSubject: Hi\r\n\r\nBody";

        $log = $this->core->send($user, [
            'from' => 'hello@example.com',
            'to' => ['user@dest.com'],
            'raw' => $raw,
        ]);

        $this->assertSame('accepted', $log->status);
        $this->assertSame('fake-raw-message-id', $log->ses_message_id);
    }

    /** @return array<string, array{0: string}> */
    public static function spoofedRawFromHeaders(): array
    {
        return [
            'verified address hidden in the display name' => ['From: "<hello@example.com>" <ceo@othertenant.com>
Subject: Hi

Body'],
            'verified address hidden in a comment' => ['From: ceo@othertenant.com (<hello@example.com>)
Subject: Hi

Body'],
            'two mailboxes' => ['From: <hello@example.com>, ceo@othertenant.com
Subject: Hi

Body'],
            'two mailboxes across a folded line' => ['From: <hello@example.com>
 , ceo@othertenant.com
Subject: Hi

Body'],
            'two From headers' => ['From: hello@example.com
From: ceo@othertenant.com
Subject: Hi

Body'],
        ];
    }

    #[DataProvider('spoofedRawFromHeaders')]
    public function test_raw_send_refuses_an_ambiguous_mime_from(string $raw): void
    {
        $user = $this->verifiedUser();

        try {
            $this->core->send($user, ['from' => 'hello@example.com', 'to' => ['user@dest.com'], 'raw' => $raw]);
            $this->fail('An ambiguous From: header must not pass the verified-domain rail.');
        } catch (SendRejected) {
            $this->assertSame([], $this->fakeSes->rawRecipients, 'SES must never be called');
        }
    }

    public function test_raw_send_accepts_quoted_and_folded_display_names(): void
    {
        $user = $this->verifiedUser();

        foreach ([
            'From: "Hello, Team" <hello@example.com>
Subject: Hi

Body',
            'From: Hello Team
 <hello@example.com>
Subject: Hi

Body',
            'From: =?UTF-8?B?w4lxdWlwZQ==?= <hello@example.com>
Subject: Hi

Body',
        ] as $raw) {
            $log = $this->core->send($user, ['from' => 'hello@example.com', 'to' => ['user@dest.com'], 'raw' => $raw]);
            $this->assertSame('accepted', $log->status);
        }
    }

    public function test_raw_send_hands_ses_the_envelope_not_the_mime_recipients(): void
    {
        // The rails ran over the envelope. If SES were left to read the
        // message's own headers, this Bcc: would deliver to a suppressed
        // address the suppression check never saw.
        $user = $this->verifiedUser();
        Suppression::create(['user_id' => $user->id, 'address' => 'suppressed@dest.com', 'reason' => 'bounce']);
        $raw = "From: hello@example.com\r\nTo: user@dest.com\r\nBcc: suppressed@dest.com\r\nSubject: Hi\r\n\r\nBody";

        $log = $this->core->send($user, [
            'from' => 'hello@example.com',
            'to' => ['user@dest.com'],
            'raw' => $raw,
        ]);

        $this->assertSame('accepted', $log->status);
        $this->assertSame([['user@dest.com']], $this->fakeSes->rawRecipients);
    }

    public function test_raw_send_with_too_many_envelope_recipients_never_reaches_ses(): void
    {
        $user = $this->verifiedUser();
        $recipients = array_map(fn ($i) => "user{$i}@dest.com", range(1, SendCore::MAX_RECIPIENTS_PER_MESSAGE + 1));
        $raw = "From: hello@example.com\r\nSubject: Hi\r\n\r\nBody";

        try {
            $this->core->send($user, ['from' => 'hello@example.com', 'to' => $recipients, 'raw' => $raw]);
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('too_many_recipients', $e->reason);
        }

        $this->assertSame([], $this->fakeSes->rawRecipients);
    }

    public function test_can_send_from_a_subdomain_of_a_verified_domain(): void
    {
        $user = $this->verifiedUser(); // verifies example.com

        $log = $this->core->send($user, $this->payload(['from' => 'news@news.example.com']));
        $this->assertSame('accepted', $log->status);
        // Attributed to the verified parent domain row.
        $this->assertSame('example.com', $log->domain->domain);
    }

    public function test_can_send_from_a_deep_subdomain_of_a_verified_domain(): void
    {
        $user = $this->verifiedUser(); // verifies example.com

        $log = $this->core->send($user, $this->payload(['from' => 'hi@a.b.example.com']));
        $this->assertSame('accepted', $log->status);
    }

    public function test_subdomain_send_rejected_without_a_verified_parent(): void
    {
        $user = $this->verifiedUser(); // verifies example.com only

        $this->expectException(SendRejected::class);
        $this->core->send($user, $this->payload(['from' => 'x@news.other.com']));
    }

    public function test_verifying_a_subdomain_does_not_grant_the_parent_or_siblings(): void
    {
        // User verified ONLY news.example.com - must not be able to send from the
        // parent (example.com) or a sibling (mail.example.com).
        $user = User::factory()->create();
        Domain::create([
            'user_id' => $user->id,
            'domain' => 'news.example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);

        // Exact subdomain still works.
        $this->assertSame('accepted', $this->core->send($user, $this->payload(['from' => 'a@news.example.com']))->status);

        // Parent is off-limits.
        try {
            $this->core->send($user, $this->payload(['from' => 'a@example.com']));
            $this->fail('expected rejection for the parent domain');
        } catch (SendRejected) {
            // expected
        }

        // Sibling is off-limits.
        $this->expectException(SendRejected::class);
        $this->core->send($user, $this->payload(['from' => 'a@mail.example.com']));
    }

    public function test_rejections_are_logged_with_the_reason(): void
    {
        // Rails used to refuse invisibly; every rejection must now leave a
        // 'rejected' row so the dashboard shows WHY a send never went out.
        $user = $this->verifiedUser(['is_paused' => true]);

        try {
            $this->core->send($user, $this->payload(), channel: 'smtp');
            $this->fail('expected SendRejected');
        } catch (SendRejected) {
            // expected
        }

        $log = $user->sendLogs()->sole();
        $this->assertSame('rejected', $log->status);
        $this->assertStringStartsWith('account_paused:', $log->error);
        $this->assertSame('user@dest.com', $log->to_address);
        $this->assertSame('smtp', $log->channel);
    }

    public function test_quota_rejection_is_logged(): void
    {
        $user = $this->verifiedUser(['daily_limit' => 1]);
        $this->core->send($user, $this->payload());

        try {
            $this->core->send($user, $this->payload());
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('quota_exceeded', $e->reason);
        }

        $rejected = $user->sendLogs()->where('status', 'rejected')->sole();
        $this->assertStringStartsWith('quota_exceeded:', $rejected->error);
        // The rejected attempt is attributed to the resolved domain.
        $this->assertSame('example.com', $rejected->domain->domain);
        // The accepted send is untouched and quota still reads 1.
        $this->assertSame(1, QuotaCounter::currentDayCount($user));
    }

    public function test_rejected_rows_do_not_dilute_reputation_rates(): void
    {
        // 3 bounces in 50 real sends = 6% > the 4% limit -> must open a
        // review. With rejected rows in the denominator (the old bug) the
        // rate would read 3/250 = 1.2% and nothing would happen.
        $user = $this->verifiedUser();

        foreach (array_merge(
            array_fill(0, 47, 'accepted'),
            array_fill(0, 3, 'bounced'),
            array_fill(0, 200, 'rejected'),
        ) as $status) {
            $user->sendLogs()->create([
                'from_address' => 'hello@example.com',
                'to_address' => 'user@dest.com',
                'channel' => 'api',
                'status' => $status,
            ]);
        }

        (new SuppressionService($this->fakeSes()))->evaluateReputation($user);

        $this->assertNotNull($user->fresh()->openReview(), 'bounce rate must be computed over sent rows only');
    }

    public function test_bare_from_is_sent_unchanged(): void
    {
        $user = $this->verifiedUser();

        $this->core->send($user, $this->payload());

        $this->assertSame('hello@example.com', $this->sentFrom());
    }

    public function test_display_name_in_from_reaches_ses(): void
    {
        // Resend-style HTTP API input: from = "Name <addr>". The name must
        // survive to SES (Gmail shows the address local part without it) while
        // rails and the log row keep using the bare address.
        $user = $this->verifiedUser();

        $log = $this->core->send($user, $this->payload(['from' => 'Run Event <hello@example.com>']));

        $this->assertSame('"Run Event" <hello@example.com>', $this->sentFrom());
        $this->assertSame('hello@example.com', $log->from_address);
        $this->assertSame('example.com', $log->domain->domain);
    }

    public function test_from_name_field_reaches_ses(): void
    {
        // The SMTP daemon forwards the parsed display name separately.
        $user = $this->verifiedUser();

        $this->core->send($user, $this->payload(['from_name' => 'Run Event']));

        $this->assertSame('"Run Event" <hello@example.com>', $this->sentFrom());
    }

    public function test_from_name_field_wins_over_name_embedded_in_from(): void
    {
        $user = $this->verifiedUser();

        $this->core->send($user, $this->payload([
            'from' => 'Embedded <hello@example.com>',
            'from_name' => 'Run Event',
        ]));

        $this->assertSame('"Run Event" <hello@example.com>', $this->sentFrom());
    }

    public function test_from_name_strips_header_injection_and_escapes_quotes(): void
    {
        // The name is customer input: CR/LF must never reach the From: header,
        // and embedded quotes/backslashes must be escaped per RFC 5322.
        $user = $this->verifiedUser();

        $this->core->send($user, $this->payload([
            'from_name' => "Run\r\nBcc: evil@x.com \"Event\" \\",
        ]));

        $this->assertSame(
            '"Run Bcc: evil@x.com \\"Event\\" \\\\" <hello@example.com>',
            $this->sentFrom(),
        );
    }

    public function test_non_ascii_from_name_is_mime_encoded(): void
    {
        $user = $this->verifiedUser();

        $this->core->send($user, $this->payload(['from_name' => "Aktivit\u{00E9}"]));

        $this->assertSame('=?UTF-8?B?QWt0aXZpdMOp?= <hello@example.com>', $this->sentFrom());
    }

    public function test_failed_filter_returns_both_failed_and_rejected(): void
    {
        $user = $this->verifiedUser();
        foreach (['accepted', 'failed', 'rejected'] as $status) {
            $user->sendLogs()->create([
                'from_address' => 'hello@example.com',
                'to_address' => "{$status}@dest.com",
                'channel' => 'api',
                'status' => $status,
            ]);
        }

        Sanctum::actingAs($user);
        $rows = $this->getJson('/api/send-logs?status=failed')->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(
            ['failed', 'rejected'],
            array_column($rows, 'status'),
        );
    }
}
