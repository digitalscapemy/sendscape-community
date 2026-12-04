<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SendCore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Request validation on the public send endpoint. None of these need a
 * verified domain: every case is refused before SendCore runs.
 */
class EmailApiValidationTest extends TestCase
{
    use RefreshDatabase;

    protected string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->key = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        // Drop the dashboard session so the /v1 calls authenticate by key alone.
        $this->app['auth']->forgetGuards();
    }

    protected function send(array $payload)
    {
        return $this->withToken($this->key)->postJson('/v1/emails', $payload);
    }

    protected function payload(array $over = []): array
    {
        return array_merge([
            'from' => 'hi@example.com',
            'to' => ['dest@example.com'],
            'subject' => 'Hi',
            'text' => 'Hello',
        ], $over);
    }

    public function test_a_scalar_to_is_validated_as_an_email(): void
    {
        $this->send($this->payload(['to' => 'not-an-email']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to.0']);
    }

    public function test_more_than_the_recipient_cap_is_refused_at_validation(): void
    {
        $to = array_map(fn ($i) => "u{$i}@example.com", range(1, SendCore::MAX_RECIPIENTS_PER_MESSAGE + 1));

        $this->send($this->payload(['to' => $to]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to']);
    }

    public function test_an_oversized_body_is_refused(): void
    {
        $this->send($this->payload(['html' => str_repeat('a', 512001)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['html']);
    }

    public function test_an_empty_to_array_is_refused(): void
    {
        $this->send($this->payload(['to' => []]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to']);
    }

    public function test_the_endpoint_is_rate_limited_per_key_owner(): void
    {
        // Invalid payloads keep every request cheap (no send_logs row).
        $bad = ['from' => 'hi@example.com', 'to' => ['dest@example.com'], 'text' => 'no subject'];

        for ($i = 0; $i < 600; $i++) {
            $this->send($bad)->assertStatus(422);
        }

        $this->send($bad)
            ->assertStatus(429)
            ->assertJsonPath('error', 'rate_limited')
            ->assertHeader('Retry-After');
    }

    public function test_unknown_v1_routes_use_the_api_error_envelope(): void
    {
        $this->withToken($this->key)->getJson('/v1/nope')
            ->assertStatus(404)
            ->assertJsonStructure(['error', 'message'])
            ->assertJsonPath('error', 'not_found');
    }
}
