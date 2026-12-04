<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailApiBatchTest extends TestCase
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
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        Sanctum::actingAs($this->user);
        $this->key = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        $this->app['auth']->forgetGuards();
    }

    protected function batch(mixed $body, array $headers = [])
    {
        $this->flushHeaders();

        return $this->withToken($this->key)->withHeaders($headers)->postJson('/v1/emails/batch', $body);
    }

    protected function message(array $over = []): array
    {
        return array_merge(['from' => 'hi@example.com', 'to' => ['dest@example.com'], 'subject' => 'Hi', 'text' => 'Hello'], $over);
    }

    public function test_the_body_must_be_a_list_of_one_to_one_hundred_messages(): void
    {
        $this->batch(['from' => 'x'])->assertStatus(422)->assertJsonPath('error', 'invalid_batch');
        $this->batch([])->assertStatus(422)->assertJsonPath('error', 'invalid_batch');
        $this->batch(array_fill(0, 101, $this->message()))->assertStatus(422)->assertJsonPath('error', 'invalid_batch');
        $this->assertSame(0, $this->ses->calls);
    }

    public function test_one_bad_message_fails_the_whole_batch_before_anything_is_sent(): void
    {
        $response = $this->batch([
            $this->message(),
            $this->message(['to' => ['not-an-email']]),
            $this->message(['attachments' => [['filename' => 'a.txt', 'content' => 'eA==']]]),
            $this->message(['subject' => null, 'html' => null, 'text' => null]),
        ])->assertStatus(422)->assertJsonPath('error', 'batch_validation_failed');

        $errors = $response->json('errors');
        $this->assertSame([1, 2, 3], array_keys($errors));
        $this->assertSame('validation_failed', $errors['1']['error']);
        $this->assertArrayHasKey('to.0', $errors['1']['fields']);
        $this->assertSame('attachments_not_allowed_in_batch', $errors['2']['error']);
        $this->assertSame('validation_failed', $errors['3']['error']);

        $this->assertSame(0, $this->ses->calls);
        $this->assertSame(0, SendLog::count());
    }

    public function test_messages_are_sent_in_order_each_with_its_own_quota_unit_and_result(): void
    {
        Suppression::create(['user_id' => $this->user->id, 'address' => 'blocked@dest.com', 'reason' => 'bounce']);

        $data = $this->batch([
            $this->message(['subject' => 'one']),
            $this->message(['to' => 'blocked@dest.com']),
            $this->message(['subject' => 'three']),
        ])->assertOk()->json('data');

        $this->assertCount(3, $data);
        $this->assertSame('accepted', $data[0]['status']);
        $this->assertSame('recipient_suppressed', $data[1]['error']);
        $this->assertSame('accepted', $data[2]['status']);
        $this->assertSame(['one', 'three'], SendLog::where('status', 'accepted')->orderBy('id')->pluck('subject')->all());
        $this->assertSame(2, QuotaCounter::currentDayCount($this->user));
        $this->assertSame(2, $this->ses->calls);
    }

    public function test_an_exhausted_quota_ends_the_batch_without_a_rejected_row_per_message(): void
    {
        $this->user->forceFill(['daily_limit' => 2])->save();

        $data = $this->batch(array_fill(0, 5, $this->message()))->assertOk()->json('data');

        $this->assertSame('accepted', $data[1]['status']);
        foreach ([2, 3, 4] as $i) {
            $this->assertSame('quota_exceeded', $data[$i]['error']);
        }
        $this->assertSame(2, $this->ses->calls);
        $this->assertSame(1, SendLog::where('status', 'rejected')->count(), 'only the message that hit the wall is logged');
    }

    public function test_the_batch_endpoint_has_its_own_rate_limit(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->batch([$this->message()])->assertOk();
        }

        $this->batch([$this->message()])->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    }

    public function test_a_batch_replays_as_one_unit_under_an_idempotency_key(): void
    {
        $body = [$this->message(['subject' => 'a']), $this->message(['subject' => 'b'])];

        $first = $this->batch($body, ['Idempotency-Key' => 'batch-1'])->assertOk()->json('data');
        $replay = $this->batch($body, ['Idempotency-Key' => 'batch-1'])->assertOk()->assertHeader('Idempotency-Replayed', 'true')->json('data');

        $this->assertSame($first, $replay);
        $this->assertSame(2, $this->ses->calls);
    }
}
