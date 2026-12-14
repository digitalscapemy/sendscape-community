<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceIdempotency;
use App\Jobs\DeliverDeferredSend;
use App\Models\ApiKey;
use App\Models\DeferredSend;
use App\Models\Domain;
use App\Models\IdempotencyKey;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Audit 2026-12-07:
 *  M18 - a crash in the middle of a batch is that message's result, not the
 *        end of the request; once anything was sent the Idempotency-Key is
 *        never released (a client retry would resend it).
 *  L20 - a queued send is claimed (queued -> sending) right before the
 *        provider call; one whose previous attempt died after that claim is
 *        marked interrupted, never handed to the provider a second time.
 */
class SendRetrySafetyTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $ses;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->ses = new class extends SesClient
        {
            public int $calls = 0;

            public ?\Closure $onSend = null;

            public function __construct() {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->calls++;
                if ($this->onSend) {
                    ($this->onSend)();
                }

                return 'fake-'.$this->calls;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);

        $this->user = User::factory()->create(['daily_limit' => 1000, 'monthly_limit' => 10000]);
        Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    protected function mintKey(): string
    {
        Sanctum::actingAs($this->user);
        $plaintext = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        $this->app['auth']->forgetGuards();

        return $plaintext;
    }

    protected function message(string $to): array
    {
        return ['from' => 'hi@example.com', 'to' => [$to], 'subject' => 'Hi', 'text' => 'Hello'];
    }

    // ------------------------------------------------------------- M18

    public function test_a_crashing_message_is_its_own_result_and_the_key_is_kept(): void
    {
        $key = $this->mintKey();

        // The second message blows up inside SendCore (not a SendRejected).
        $core = new class($this->ses) extends SendCore
        {
            public int $n = 0;

            public function send(User $user, array $payload, string $channel = 'api'): SendLog
            {
                if (++$this->n === 2) {
                    throw new \RuntimeException('boom');
                }

                return parent::send($user, $payload, $channel);
            }
        };
        $this->app->instance(SendCore::class, $core);

        $batch = fn () => $this->flushHeaders()->withToken($key)->withHeaders(['Idempotency-Key' => 'b-1'])
            ->postJson('/v1/emails/batch', [$this->message('a@dest.com'), $this->message('b@dest.com'), $this->message('c@dest.com')]);

        $batch()->assertOk()
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.1.error', 'internal_error')
            ->assertJsonPath('data.2.status', 'accepted');
        $this->assertSame(2, $this->ses->calls);

        // The retry replays; nothing goes out twice.
        $batch()->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(2, $this->ses->calls);
    }

    public function test_the_key_is_not_released_when_the_request_dies_after_a_send(): void
    {
        $apiKey = ApiKey::mint($this->user, 'k')[0];
        $request = Request::create('/v1/emails', 'POST', $this->message('a@dest.com'));
        $request->headers->set('Idempotency-Key', 'late-crash');
        $request->attributes->set('api_key', $apiKey);

        try {
            (new EnforceIdempotency)->handle($request, function (Request $r) {
                $r->attributes->set('idempotency.sent', true);
                throw new \RuntimeException('after the provider call');
            });
            $this->fail('The exception must propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('after the provider call', $e->getMessage());
        }

        $row = IdempotencyKey::sole();
        $this->assertSame('completed', $row->status);
        $this->assertSame(500, $row->response_status);

        // Nothing was sent: the key is released as before.
        $request2 = Request::create('/v1/emails', 'POST', $this->message('b@dest.com'));
        $request2->headers->set('Idempotency-Key', 'early-crash');
        $request2->attributes->set('api_key', $apiKey);
        try {
            (new EnforceIdempotency)->handle($request2, fn () => throw new \RuntimeException('before'));
        } catch (\RuntimeException) {
        }
        $this->assertSame(1, IdempotencyKey::count());
    }

    // ------------------------------------------------------------- L20

    /** A fast-lane send parks as `queued` with quota reserved. */
    protected function queued(): array
    {
        Queue::fake();
        Domain::where('user_id', $this->user->id)->update(['fast_lane_at' => now()]);
        $core = app(SendCore::class);
        $log = $core->send($this->user, ['from' => 'hi@example.com', 'to' => ['a@dest.com'], 'subject' => 'Hi', 'html' => '<p>Hi</p>']);
        $this->assertSame('queued', $log->status);

        return [$log, DeferredSend::sole()];
    }

    public function test_a_deferred_send_whose_last_attempt_died_is_interrupted_not_resent(): void
    {
        $spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = $event;
            }
        };
        $this->app->instance(WebhookDispatcher::class, $spy);
        [$log, $deferred] = $this->queued();
        $reserved = QuotaCounter::where('user_id', $this->user->id)->sum('count');

        // What a worker killed mid hand-off leaves: the row claimed `sending`.
        SendLog::whereKey($log->id)->update(['status' => 'sending']);

        (new DeliverDeferredSend($deferred->id))->handle(app(SendCore::class));

        $this->assertSame(0, $this->ses->calls);
        $log->refresh();
        $this->assertSame('failed', $log->status);
        $this->assertStringStartsWith('interrupted:', $log->error);
        $this->assertSame(0, DeferredSend::count());
        // Quota kept: the message may have gone out.
        $this->assertEquals($reserved, QuotaCounter::where('user_id', $this->user->id)->sum('count'));
        $this->assertContains('email.failed', $spy->events);
    }

    public function test_a_clean_attempt_claims_then_delivers(): void
    {
        [$log, $deferred] = $this->queued();

        $seen = null;
        $this->ses->onSend = function () use ($log, &$seen) {
            $seen = SendLog::find($log->id)->status;
        };

        (new DeliverDeferredSend($deferred->id))->handle(app(SendCore::class));

        $this->assertSame('sending', $seen, 'claimed before the provider call');
        $this->assertSame(1, $this->ses->calls);
        $this->assertSame('accepted', $log->fresh()->status);
        $this->assertSame(0, DeferredSend::count());
        $this->assertSame(3, (new DeliverDeferredSend($deferred->id))->maxExceptions);
    }

    public function test_a_worker_killed_while_waiting_for_a_slot_is_retried_not_failed(): void
    {
        [$log, $deferred] = $this->queued();

        // The first attempt died before the claim (e.g. mid fast-lane wait):
        // nothing marks it, the row is still `queued`, the retry sends it once.
        $this->assertSame('queued', $log->fresh()->status);
        (new DeliverDeferredSend($deferred->id))->handle(app(SendCore::class));

        $this->assertSame(1, $this->ses->calls);
        $this->assertSame('accepted', $log->fresh()->status);
    }

    public function test_a_lost_claim_stops_without_sending(): void
    {
        [$log, $deferred] = $this->queued();

        // Another attempt claims the row between the re-checks and the claim.
        $core = new class($this->ses) extends SendCore
        {
            public ?int $logId = null;

            protected function firstSuppressed(User $user, array $recipients): ?string
            {
                SendLog::whereKey($this->logId)->update(['status' => 'sending']);

                return null;
            }
        };
        $core->logId = $log->id;

        $this->assertNull($core->deliverDeferred($deferred));
        $this->assertSame(0, $this->ses->calls);
        $this->assertSame('sending', $log->fresh()->status);
        $this->assertSame(1, DeferredSend::count(), 'the attempt holding the claim finishes it');
    }

    public function test_an_expired_job_with_a_claimed_row_is_interrupted(): void
    {
        [$log, $deferred] = $this->queued();
        SendLog::whereKey($log->id)->update(['status' => 'sending']);

        (new DeliverDeferredSend($deferred->id))->failed(new \RuntimeException('timeout'));

        $this->assertSame('failed', $log->fresh()->status);
        $this->assertStringStartsWith('interrupted:', $log->fresh()->error);
        $this->assertSame(0, DeferredSend::count());
    }

    public function test_sending_is_excluded_from_rates_and_public_as_queued(): void
    {
        [$log] = $this->queued();
        SendLog::whereKey($log->id)->update(['status' => 'sending']);

        $this->assertSame(0, SendLog::sent()->count());
        $this->assertSame(1, SendLog::statusFilter('accepted')->count());
        $this->assertSame('queued', $log->fresh()->presentPublic()['status']);
        $this->assertSame(1, SendLog::statusFilter('queued')->count(), 'filter matches the public status');
    }

    public function test_an_exception_before_the_provider_call_hands_the_claim_back(): void
    {
        [$log, $deferred] = $this->queued();

        // Thrown inside deliver() before the provider is reached (tenant /
        // configuration-set lookup): the job's retry must send it, not fail it.
        $core = new class($this->ses) extends SendCore
        {
            public bool $boom = true;

            protected function tenantFor(User $user, Domain $domain): ?string
            {
                if ($this->boom) {
                    throw new \RuntimeException('db blip');
                }

                return parent::tenantFor($user, $domain);
            }
        };

        try {
            $core->deliverDeferred($deferred);
            $this->fail('expected the exception to propagate');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->ses->calls);
        $this->assertSame('queued', $log->fresh()->status);
        $this->assertSame(1, DeferredSend::count());

        $core->boom = false;
        $this->assertNull($core->deliverDeferred($deferred->fresh()));
        $this->assertSame(1, $this->ses->calls);
        $this->assertSame('accepted', $log->fresh()->status);
    }

    public function test_the_suppression_recheck_is_one_query(): void
    {
        [$log, $deferred] = $this->queued();
        Suppression::create(['user_id' => $this->user->id, 'address' => 'A@dest.com', 'reason' => 'bounce']);

        DB::enableQueryLog();
        app(SendCore::class)->deliverDeferred($deferred);
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '"suppressions"'));
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertSame(0, $this->ses->calls);
        $this->assertSame('rejected', $log->fresh()->status);
    }
}
