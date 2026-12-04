<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AvatarApiTest extends TestCase
{
    use RefreshDatabase;

    /** A real, decodable 1x1 transparent PNG. */
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function test_guests_cannot_touch_avatar(): void
    {
        $this->putJson('/api/settings/avatar', ['avatar' => 'data:image/png;base64,'.self::PNG_1X1])
            ->assertStatus(401);

        $this->deleteJson('/api/settings/avatar')->assertStatus(401);
    }

    public function test_user_can_upload_avatar(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->putJson('/api/settings/avatar', [
            'avatar' => 'data:image/png;base64,'.self::PNG_1X1,
        ]);

        $response->assertOk();
        $this->assertStringStartsWith('data:image/png;base64,', $response->json('data.avatar'));
        $this->assertStringStartsWith('data:image/png;base64,', $user->fresh()->avatar);
    }

    public function test_upload_replaces_existing_google_avatar_url(): void
    {
        $user = User::factory()->create(['avatar' => 'https://lh3.googleusercontent.com/a/photo']);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/avatar', ['avatar' => 'data:image/png;base64,'.self::PNG_1X1])
            ->assertOk();

        $this->assertStringStartsWith('data:image/png;base64,', $user->fresh()->avatar);
    }

    public function test_rejects_disallowed_mime_prefixes(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/settings/avatar', ['avatar' => 'data:image/gif;base64,'.self::PNG_1X1])
            ->assertStatus(422);

        $this->putJson('/api/settings/avatar', ['avatar' => 'data:text/plain;base64,'.self::PNG_1X1])
            ->assertStatus(422);

        $this->putJson('/api/settings/avatar', ['avatar' => 'https://example.com/avatar.png'])
            ->assertStatus(422);
    }

    public function test_rejects_invalid_base64(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/settings/avatar', ['avatar' => 'data:image/png;base64,%%not-base64%%'])
            ->assertStatus(422);
    }

    public function test_rejects_valid_base64_that_is_not_an_image(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/settings/avatar', [
            'avatar' => 'data:image/png;base64,'.base64_encode('hello world, definitely not pixels'),
        ])->assertStatus(422);
    }

    public function test_rejects_oversize_payload(): void
    {
        Sanctum::actingAs(User::factory()->create());

        // ~220K chars of base64 blows past the 200,000-char validation cap.
        $this->putJson('/api/settings/avatar', [
            'avatar' => 'data:image/png;base64,'.base64_encode(str_repeat('a', 165 * 1024)),
        ])->assertStatus(422);
    }

    public function test_user_can_remove_avatar(): void
    {
        $user = User::factory()->create(['avatar' => 'data:image/png;base64,'.self::PNG_1X1]);
        Sanctum::actingAs($user);

        $response = $this->deleteJson('/api/settings/avatar');

        $response->assertOk();
        $this->assertNull($response->json('data.avatar'));
        $this->assertNull($user->fresh()->avatar);
    }

    public function test_remove_is_idempotent_when_no_avatar(): void
    {
        $user = User::factory()->create(['avatar' => null]);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/avatar')->assertOk();
        $this->assertNull($user->fresh()->avatar);
    }

    public function test_avatar_endpoints_do_not_touch_other_fields(): void
    {
        $user = User::factory()->create(['name' => 'Original Name']);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/avatar', ['avatar' => 'data:image/png;base64,'.self::PNG_1X1])
            ->assertOk();

        $this->assertSame('Original Name', $user->fresh()->name);
    }
}
