<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminLoginActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_sign_in_stamps_the_last_login_ip_and_the_list_shows_both_ips(): void
    {
        $user = User::factory()->create(['email' => 'a@example.com']);
        $user->forceFill(['signup_ip' => '198.51.100.1'])->save();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'password'])
            ->assertOk();

        $user->refresh();
        $this->assertSame('203.0.113.50', $user->last_login_ip);
        $this->assertNotNull($user->last_login_at);

        Sanctum::actingAs(User::factory()->superadmin()->create());

        $row = collect($this->getJson('/api/superadmin/users')->assertOk()->json('data'))->firstWhere('id', $user->id);
        $this->assertSame('198.51.100.1', $row['signup_ip']);
        $this->assertSame('203.0.113.50', $row['last_login_ip']);
    }

    public function test_login_activity_lists_successful_and_failed_sign_ins_with_ip(): void
    {
        User::factory()->create(['email' => 'b@example.com']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/auth/login', ['email' => 'b@example.com', 'password' => 'wrong-password'])
            ->assertStatus(422);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
            ->postJson('/api/auth/login', ['email' => 'b@example.com', 'password' => 'password'])
            ->assertOk();

        $user = User::where('email', 'b@example.com')->sole();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $data = $this->getJson("/api/superadmin/users/{$user->id}/logins")->assertOk()->json('data');

        $this->assertCount(2, $data);
        $this->assertSame(['auth.login', '203.0.113.8'], [$data[0]['event'], $data[0]['ip_address']]);
        $this->assertSame(['auth.login_failed', '203.0.113.7'], [$data[1]['event'], $data[1]['ip_address']]);
    }

    public function test_login_activity_is_superadmin_only(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson("/api/superadmin/users/{$user->id}/logins")->assertForbidden();
    }
}
