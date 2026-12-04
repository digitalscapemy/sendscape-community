<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Services\SuppressionService;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SandboxSendTest extends TestCase
{
    use RefreshDatabase;

    protected SendCore $core;

    protected SesClient $ses;

    protected WebhookDispatcher $spy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ses = new class extends SesClient
        {
            public int $calls = 0;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->calls++;

                return 'real-message-id';
            }

            public function suppress(string $address, string $reason, ?string $tenantName = null): bool
            {
                return true;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);
        $this->core = new SendCore($this->ses);

        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = ['event' => $event, 'data' => $data];
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);
    }

    protected function verifiedUser(): User
    {
        $user = User::factory()->create();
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
        return array_merge(['from' => 'hello@example.com', 'to' => ['delivered@sandbox.sendscape.ai'], 'subject' => 'Hi', 'text' => 'Hi'], $over);
    }

    protected function events(): array
    {
        return array_column($this->spy->events, 'event');
    }

    public function test_delivered_runs_the_lifecycle_without_ses_or_quota(): void
    {
        $user = $this->verifiedUser();

        $log = $this->core->send($user, $this->payload());

        $this->assertSame('delivered', $log->fresh()->status);
        $this->assertSame('sandbox', $log->channel);
        $this->assertStringStartsWith('sandbox-', $log->ses_message_id);
        $this->assertNotNull($log->domain_id);
        $this->assertSame(0, $this->ses->calls);
        $this->assertSame(0, QuotaCounter::currentDayCount($user));
        $this->assertSame(['email.sent', 'email.delivered'], $this->events());
        $this->assertSame('250 2.0.0 OK (sandbox)', $this->spy->events[1]['data']['delivery']['smtp_response']);
    }

    public function test_bounced_and_complained_emit_their_events_but_never_suppress(): void
    {
        $user = $this->verifiedUser();

        $bounced = $this->core->send($user, $this->payload(['to' => 'Bounced+order42@Sandbox.Sendscape.ai']));
        $this->assertSame('bounced', $bounced->fresh()->status);
        $this->assertSame('Permanent', $this->spy->events[1]['data']['bounce']['type']);
        $this->assertStringContainsString('550 5.1.1', $this->spy->events[1]['data']['bounce']['diagnostic_code']);

        $complained = $this->core->send($user, $this->payload(['to' => 'complained@sandbox.sendscape.ai']));
        $this->assertSame('complained', $complained->fresh()->status);
        $this->assertSame('abuse', $this->spy->events[3]['data']['complaint']['feedback_type']);

        $this->assertSame(['email.sent', 'email.bounced', 'email.sent', 'email.complained'], $this->events());
        $this->assertSame(0, Suppression::count());
    }

    public function test_suppressed_raises_the_real_verdict_without_writing_a_suppression(): void
    {
        $user = $this->verifiedUser();

        try {
            $this->core->send($user, $this->payload(['to' => 'suppressed+x@sandbox.sendscape.ai']));
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('recipient_suppressed', $e->reason);
        }

        $this->assertSame(0, Suppression::count());
        $row = SendLog::latest('id')->first();
        $this->assertSame('rejected', $row->status);
        $this->assertSame('sandbox', $row->channel);
        $this->assertSame([], $this->events());
    }

    public function test_the_onboarding_sender_works_without_a_verified_domain_for_sandbox_only_messages(): void
    {
        $user = User::factory()->create(); // no domain at all

        $log = $this->core->send($user, $this->payload(['from' => 'Onboarding@Sendscape.ai']));
        $this->assertSame('delivered', $log->fresh()->status);
        $this->assertNull($log->domain_id);

        try {
            $this->core->send($user, $this->payload(['from' => 'onboarding@sendscape.ai', 'to' => 'real@dest.com']));
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('domain_not_verified', $e->reason);
        }
    }

    public function test_mixed_and_unknown_sandbox_addresses_are_refused(): void
    {
        $user = $this->verifiedUser();

        try {
            $this->core->send($user, $this->payload(['to' => ['delivered@sandbox.sendscape.ai', 'real@dest.com']]));
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('sandbox_mixed_recipients', $e->reason);
        }

        try {
            $this->core->send($user, $this->payload(['to' => 'typo@sandbox.sendscape.ai']));
            $this->fail('expected SendRejected');
        } catch (SendRejected $e) {
            $this->assertSame('invalid_sandbox_address', $e->reason);
        }

        $this->assertSame(2, SendLog::where('status', 'rejected')->where('channel', 'sandbox')->count());
        $this->assertSame(0, $this->ses->calls);
    }

    public function test_sandbox_rows_never_count_toward_reputation_or_stats(): void
    {
        $user = $this->verifiedUser();
        for ($i = 0; $i < 60; $i++) {
            $this->core->send($user, $this->payload(['to' => 'bounced@sandbox.sendscape.ai']));
        }

        app(SuppressionService::class)->evaluateReputation($user);
        $this->assertFalse($user->fresh()->is_paused);

        Sanctum::actingAs($user);
        $this->getJson('/api/stats/sends')->assertOk()->assertJsonPath('data.totals.sent', 0);
        $this->getJson('/api/overview')->assertOk()->assertJsonPath('data.reputation.total', 0);
        $this->assertSame(60, $user->sendLogs()->count());
    }
}
