<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\ApiKey;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Support\EmailPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M6: the sender is parsed strictly (exactly one mailbox) on every door -
 * API validation, the key-domain rail, SendCore::send() and
 * SendCore::sendBroadcast() - and H3: a broadcast From must resolve to the
 * broadcast's own verified domain.
 */
class SendFromHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $ses;

    protected User $user;

    protected Domain $mine;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->ses = new class extends SesClient
        {
            public array $sent = [];

            public function __construct() {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sent[] = compact('from', 'to');

                return 'fake-'.count($this->sent);
            }
        };
        $this->app->instance(SesClient::class, $this->ses);

        $this->user = User::factory()->create(['daily_limit' => 1000, 'monthly_limit' => 10000]);
        $this->mine = $this->verified($this->user, 'mine.com');
    }

    protected function verified(User $user, string $domain): Domain
    {
        return Domain::create([
            'user_id' => $user->id, 'domain' => $domain, 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    public static function multiMailboxFroms(): array
    {
        return [
            'comma list' => ['a@other.com,b@mine.com'],
            'comma list, spaced' => ['a@other.com, b@mine.com'],
            'named then bare' => ['Name <a@other.com>, b@mine.com'],
            'semicolon list' => ['a@other.com;b@mine.com'],
            'two angle addrs' => ['<a@other.com> <b@mine.com>'],
            'quoted addr as name' => ['"<b@mine.com>" a@other.com'],
            'space inside address' => ['a @mine.com'],
            'not an address' => ['mine.com'],
        ];
    }

    #[DataProvider('multiMailboxFroms')]
    public function test_send_core_refuses_anything_but_one_mailbox(string $from): void
    {
        try {
            app(SendCore::class)->send($this->user, ['from' => $from, 'to' => ['dest@example.net'], 'subject' => 'Hi', 'text' => 'x']);
            $this->fail('expected invalid_from');
        } catch (SendRejected $e) {
            $this->assertSame('invalid_from', $e->reason);
            $this->assertSame(422, $e->status);
        }

        $this->assertCount(0, $this->ses->sent);
        $this->assertSame('rejected', SendLog::sole()->status);
    }

    #[DataProvider('multiMailboxFroms')]
    public function test_the_api_payload_refuses_it_as_a_field_error(string $from): void
    {
        $this->expectException(ValidationException::class);

        EmailPayload::validate(['from' => $from, 'to' => ['dest@example.net'], 'subject' => 'Hi', 'text' => 'x']);
    }

    public function test_the_public_api_answers_422_and_sends_nothing(): void
    {
        [, $plain] = ApiKey::mint($this->user, 'k');

        foreach (['a@other.com,b@mine.com', 'Name <a@other.com>, b@mine.com'] as $from) {
            $this->flushHeaders();
            $this->withToken($plain)->postJson('/v1/emails', ['from' => $from, 'to' => ['dest@example.net'], 'subject' => 'Hi', 'text' => 'x'])
                ->assertStatus(422);
        }

        $this->assertCount(0, $this->ses->sent);
    }

    public function test_a_domain_bound_key_cannot_hide_a_foreign_mailbox_behind_its_own(): void
    {
        $this->verified($this->user, 'other.com');
        [, $plain] = ApiKey::mint($this->user, 'bound', ApiKey::PERMISSION_SENDING, $this->mine->id);

        $this->withToken($plain)->postJson('/v1/emails', ['from' => 'ceo@other.com,me@mine.com', 'to' => ['dest@example.net'], 'subject' => 'Hi', 'text' => 'x'])
            ->assertStatus(422);
        $this->assertCount(0, $this->ses->sent);
    }

    public function test_normal_senders_still_work(): void
    {
        $core = app(SendCore::class);

        foreach (['me@mine.com', 'Acme <me@mine.com>', '"Acme, Inc." <me@mine.com>', 'me@news.mine.com'] as $from) {
            $this->assertSame('accepted', $core->send($this->user, ['from' => $from, 'to' => ['dest@example.net'], 'subject' => 'Hi', 'text' => 'x'])->status, $from);
        }

        $this->assertCount(4, $this->ses->sent);
        $this->assertSame('"Acme, Inc." <me@mine.com>', $this->ses->sent[2]['from']);
    }

    public function test_send_broadcast_requires_the_from_to_resolve_to_the_given_domain(): void
    {
        $victim = User::factory()->create();
        $this->verified($victim, 'victim.com');
        $core = app(SendCore::class);

        foreach (['ceo@victim.com', 'ceo@victim.com,me@mine.com'] as $from) {
            try {
                $core->sendBroadcast($this->user, $this->mine, ['from' => $from, 'to' => 'dest@example.net', 'subject' => 'Hi', 'html' => '<p>x</p>'], 'automation');
                $this->fail("expected a refusal for {$from}");
            } catch (SendRejected $e) {
                $this->assertContains($e->reason, ['domain_not_verified', 'invalid_from', 'from_domain_mismatch'], $from);
            }
        }

        // Another of the user's own verified domains is still not THIS domain.
        $this->verified($this->user, 'second.com');
        try {
            $core->sendBroadcast($this->user, $this->mine, ['from' => 'me@second.com', 'to' => 'dest@example.net', 'subject' => 'Hi', 'html' => '<p>x</p>'], 'automation');
            $this->fail('expected from_domain_mismatch');
        } catch (SendRejected $e) {
            $this->assertSame('from_domain_mismatch', $e->reason);
        }

        $this->assertCount(0, $this->ses->sent);

        // The matching From (and a subdomain the domain covers) still sends.
        $this->assertSame('accepted', $core->sendBroadcast($this->user, $this->mine, ['from' => 'news@mine.com', 'to' => 'dest@example.net', 'subject' => 'Hi', 'html' => '<p>x</p>'], 'automation')->status);
        $this->assertSame('accepted', $core->sendBroadcast($this->user, $this->mine, ['from' => 'news@news.mine.com', 'to' => 'dest2@example.net', 'subject' => 'Hi', 'html' => '<p>x</p>'], 'automation')->status);
    }
}
