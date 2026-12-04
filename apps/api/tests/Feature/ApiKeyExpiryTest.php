<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiKeyExpiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function mint(User $user, ?int $days = null): string
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/api-keys', array_filter([
            'name' => 'Production',
            'expires_in_days' => $days,
        ]))->assertCreated()->json('plaintext');
    }

    private function send(string $key): TestResponse
    {
        return $this->withToken($key)->postJson('/v1/emails', [
            'from' => 'hi@example.com',
            'to' => 'dest@example.com',
            'subject' => 'Hi',
            'text' => 'Hello',
        ]);
    }

    /** Null expiry is the behaviour every existing key already has. */
    public function test_a_key_without_an_expiry_never_expires(): void
    {
        $user = User::factory()->create();
        $plaintext = $this->mint($user);

        $this->travel(5)->years();

        // Not a 401: it gets past authentication and fails on a real rail
        // (no verified domain) instead.
        $this->send($plaintext)->assertStatus(422);
    }

    public function test_an_expired_key_is_refused_with_its_own_error_code(): void
    {
        $user = User::factory()->create();
        $plaintext = $this->mint($user, 30);

        $this->travel(31)->days();

        $this->send($plaintext)
            ->assertStatus(401)
            // A distinct code: 'invalid_api_key' would send a customer hunting
            // for a typo that is not there.
            ->assertJsonPath('error', 'expired_api_key');
    }

    public function test_a_key_inside_its_window_still_works(): void
    {
        $user = User::factory()->create();
        $plaintext = $this->mint($user, 30);

        $this->travel(29)->days();

        $this->send($plaintext)->assertStatus(422);
    }

    public function test_only_the_offered_durations_are_accepted(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach ([7, 'soon', 0, 3650] as $bad) {
            $this->postJson('/api/api-keys', [
                'name' => 'Nope',
                'expires_in_days' => $bad,
            ])->assertStatus(422)->assertJsonValidationErrors('expires_in_days');
        }
    }

    public function test_the_list_exposes_expiry_and_last_use(): void
    {
        $user = User::factory()->create();
        $plaintext = $this->mint($user, 90);

        $row = $this->getJson('/api/api-keys')->assertOk()->json('data.0');

        $this->assertNotNull($row['expires_at']);
        $this->assertFalse($row['expired']);
        // Never used yet - the operationally useful state.
        $this->assertNull($row['last_used_at']);

        $this->send($plaintext);

        $this->assertNotNull(
            $this->getJson('/api/api-keys')->assertOk()->json('data.0.last_used_at')
        );
    }

    public function test_an_expired_key_is_flagged_in_the_list(): void
    {
        $user = User::factory()->create();
        $this->mint($user, 30);

        $this->travel(31)->days();

        $this->getJson('/api/api-keys')->assertOk()->assertJsonPath('data.0.expired', true);
    }

    public function test_expiry_is_not_mass_assignable(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/api-keys', [
            'name' => 'Sneaky',
            'expires_at' => '2099-01-01 00:00:00',
        ])->assertCreated();

        $this->assertNull(ApiKey::where('user_id', $user->id)->firstOrFail()->expires_at);
    }
}
