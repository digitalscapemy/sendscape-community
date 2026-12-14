<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceIdempotency;
use App\Models\ApiKey;
use App\Models\Domain;
use App\Models\IdempotencyKey;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected string $key;

    protected SesClient $ses;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->ses = new class extends SesClient
        {
            public int $calls = 0;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->calls++;

                return 'fake-'.$this->calls;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);

        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
        $this->key = $this->mintKey($this->user);
    }

    protected function mintKey(User $user): string
    {
        Sanctum::actingAs($user);
        $plaintext = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        $this->app['auth']->forgetGuards();

        return $plaintext;
    }

    protected function send(array $payload, ?string $idempotencyKey = null, ?string $apiKey = null)
    {
        // withHeaders() persists across requests in a test; start clean each time.
        $this->flushHeaders();
        $headers = $idempotencyKey !== null ? ['Idempotency-Key' => $idempotencyKey] : [];

        return $this->withToken($apiKey ?? $this->key)->withHeaders($headers)->postJson('/v1/emails', $payload);
    }

    protected function payload(array $over = []): array
    {
        return array_merge(['from' => 'hi@example.com', 'to' => ['dest@example.com'], 'subject' => 'Hi', 'text' => 'Hello'], $over);
    }

    public function test_a_replay_returns_the_stored_response_without_sending_again(): void
    {
        $first = $this->send($this->payload(), 'order-42')->assertStatus(202)->assertHeader('Idempotency-Key', 'order-42');
        $this->assertNull($first->headers->get('Idempotency-Replayed'));

        // Same body, keys in a different order.
        $replay = $this->send(['text' => 'Hello', 'subject' => 'Hi', 'to' => ['dest@example.com'], 'from' => 'hi@example.com'], 'order-42')
            ->assertStatus(202)
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame($first->json(), $replay->json());
        $this->assertSame(1, $this->ses->calls);
        $this->assertSame(1, SendLog::count());
        $this->assertSame(SendLog::first()->id, IdempotencyKey::first()->send_log_id);
    }

    public function test_the_same_key_with_a_different_body_is_refused(): void
    {
        $this->send($this->payload(), 'order-42')->assertStatus(202);

        $this->send($this->payload(['subject' => 'Different']), 'order-42')
            ->assertStatus(422)
            ->assertJsonPath('error', 'idempotency_key_reused');

        $this->assertSame(1, $this->ses->calls);
    }

    public function test_a_request_still_in_progress_is_409_and_a_stale_one_is_reclaimed(): void
    {
        IdempotencyKey::insertOrIgnore([
            'api_key_id' => ApiKey::first()->id,
            'key_hash' => hash('sha256', 'busy'),
            'request_hash' => EnforceIdempotency::hashBody($this->payload()),
            'status' => 'in_progress',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->send($this->payload(), 'busy')->assertStatus(409)->assertJsonPath('error', 'idempotency_in_progress');

        // Still inside the slowest live request (a 120 s batch): not stale yet.
        IdempotencyKey::query()->update(['updated_at' => now()->subSeconds(130)]);
        $this->send($this->payload(), 'busy')->assertStatus(409);

        // M18: a stalled-but-live request (slow attachment fetch, busy
        // provider) at 4 minutes still owns the key; only past 15 it is stale.
        IdempotencyKey::query()->update(['updated_at' => now()->subMinutes(4)]);
        $this->send($this->payload(), 'busy')->assertStatus(409);

        IdempotencyKey::query()->update(['updated_at' => now()->subMinutes(16)]);

        $this->send($this->payload(), 'busy')->assertStatus(202);
        $this->assertSame(1, $this->ses->calls);
    }

    public function test_the_window_is_24_hours_and_a_replay_does_not_extend_it(): void
    {
        $this->send($this->payload(), 'k')->assertStatus(202);
        $expires = IdempotencyKey::first()->expires_at;

        $this->travel(23)->hours();
        $this->send($this->payload(), 'k')->assertStatus(202)->assertHeader('Idempotency-Replayed', 'true');
        $this->assertTrue(IdempotencyKey::first()->expires_at->equalTo($expires));

        $this->travel(2)->hours();
        $this->send($this->payload(), 'k')->assertStatus(202);
        $this->assertSame(2, $this->ses->calls);
    }

    public function test_keys_are_scoped_per_api_key(): void
    {
        $second = $this->mintKey($this->user);

        $this->send($this->payload(), 'k')->assertStatus(202);
        $this->send($this->payload(), 'k', $second)->assertStatus(202);

        $this->assertSame(2, $this->ses->calls);
    }

    public function test_a_quota_429_is_not_stored_so_the_key_can_be_retried_later(): void
    {
        $this->user->forceFill(['daily_limit' => 1])->save();

        $this->send($this->payload(), 'one')->assertStatus(202);
        $this->send($this->payload(), 'two')->assertStatus(429)->assertJsonPath('error', 'quota_exceeded');
        $this->assertSame(1, IdempotencyKey::count());

        $this->user->forceFill(['daily_limit' => 100])->save();
        $this->send($this->payload(), 'two')->assertStatus(202);
        $this->assertSame(2, $this->ses->calls);
    }

    public function test_a_batch_refused_whole_by_quota_stays_retryable_but_a_partial_one_is_stored(): void
    {
        $batch = fn (string $key) => $this->flushHeaders()->withToken($this->key)
            ->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/v1/emails/batch', [$this->payload(), $this->payload(['to' => ['b@example.com']])]);

        // Nothing fits: every result is quota_exceeded, nothing went out.
        $this->user->forceFill(['daily_limit' => 0])->save();
        $batch('whole')->assertOk()->assertJsonPath('data.0.error', 'quota_exceeded');
        $this->assertSame(0, IdempotencyKey::count());

        $this->user->forceFill(['daily_limit' => 100])->save();
        $batch('whole')->assertOk()->assertJsonPath('data.1.status', 'accepted');
        $this->assertSame(2, $this->ses->calls);

        // One fits: the first was sent, so the key is kept and a retry
        // replays instead of sending the first message again.
        $this->user->forceFill(['daily_limit' => 3])->save();
        $batch('partial')->assertOk()->assertJsonPath('data.1.error', 'quota_exceeded');
        $this->user->forceFill(['daily_limit' => 100])->save();
        $batch('partial')->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(3, $this->ses->calls);
    }

    public function test_a_validation_422_is_replayed(): void
    {
        $bad = ['from' => 'hi@example.com', 'to' => ['dest@example.com'], 'text' => 'no subject'];

        $this->send($bad, 'bad')->assertStatus(422);
        $this->send($bad, 'bad')->assertStatus(422)->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(0, $this->ses->calls);
    }

    public function test_an_overlong_key_is_refused_and_no_header_means_no_idempotency(): void
    {
        $this->send($this->payload(), str_repeat('k', 257))->assertStatus(422)->assertJsonPath('error', 'idempotency_key_invalid');

        $this->send($this->payload())->assertStatus(202);
        $this->send($this->payload())->assertStatus(202);
        $this->assertSame(2, $this->ses->calls);
    }

    public function test_deleting_the_api_key_removes_its_idempotency_rows(): void
    {
        $this->send($this->payload(), 'k')->assertStatus(202);
        $this->assertSame(1, IdempotencyKey::count());

        ApiKey::query()->delete();

        $this->assertSame(0, IdempotencyKey::count());
    }
}
