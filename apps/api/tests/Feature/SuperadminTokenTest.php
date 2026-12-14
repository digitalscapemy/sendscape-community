<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\SuperadminToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Read-only operator tokens (sa_...) for the local admin MCP.
 */
class SuperadminTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function operator(): User
    {
        return User::factory()->create(['is_superadmin' => true]);
    }

    protected function bearer(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    public function test_an_operator_mints_a_token_once_and_reads_with_it(): void
    {
        $op = $this->operator();
        Sanctum::actingAs($op);

        $res = $this->postJson('/api/superadmin/api-tokens', ['name' => 'laptop', 'days' => 30])->assertCreated();
        $plain = $res->json('token');
        $this->assertStringStartsWith('sa_', $plain);
        $this->assertSame(['read'], $res->json('data.scopes'));
        $this->assertNull($this->getJson('/api/superadmin/api-tokens')->json('token'), 'the plaintext is never listed');
        $this->assertDatabaseMissing('superadmin_tokens', ['token_hash' => $plain]);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->withHeaders($this->bearer($plain))->getJson('/api/superadmin/users')->assertOk();
        $this->assertTrue(SecurityEvent::where('event', 'admin.api_token_used')->exists());
        $this->assertNotNull(SuperadminToken::first()->last_used_at);
    }

    public function test_the_token_is_read_only_and_only_on_superadmin_routes(): void
    {
        $op = $this->operator();
        $victim = User::factory()->create();
        [, $plain] = SuperadminToken::mint($op, 'cli', 7);
        $h = $this->bearer($plain);

        $this->withHeaders($h)->postJson("/api/superadmin/users/{$victim->id}/suspend", ['reason' => 'x'])
            ->assertStatus(403)->assertJsonPath('error', 'read_only_token');
        $this->assertFalse($victim->fresh()->isSuspended());

        $this->withHeaders($h)->getJson('/api/domains')->assertStatus(403)->assertJsonPath('error', 'token_not_allowed_here');
        $this->withHeaders($h)->getJson('/api/superadmin/api-tokens')->assertStatus(403);
        // %-encoded spellings route to the same place and are refused the same way.
        $this->withHeaders($h)->getJson('/api/superadmin/api%2Dtokens')->assertStatus(403);
        $this->withHeaders($h)->getJson('/api/superadmin/%61pi-tokens')->assertStatus(403);
        $this->withHeaders($h)->postJson('/api/superadmin/api-tokens', ['name' => 'x', 'days' => 7])->assertStatus(403);
    }

    public function test_revoked_expired_demoted_and_wrong_ip_tokens_are_refused(): void
    {
        $op = $this->operator();

        [$revoked, $a] = SuperadminToken::mint($op, 'a', 7);
        $revoked->forceFill(['revoked_at' => now()])->save();
        $this->withHeaders($this->bearer($a))->getJson('/api/superadmin/users')->assertStatus(401);

        [$expired, $b] = SuperadminToken::mint($op, 'b', 7);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->withHeaders($this->bearer($b))->getJson('/api/superadmin/users')->assertStatus(401);

        [, $c] = SuperadminToken::mint($op, 'c', 7, ['203.0.113.0/24']);
        $this->withHeaders($this->bearer($c))->getJson('/api/superadmin/users')->assertStatus(403)->assertJsonPath('error', 'ip_not_allowed');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeaders($this->bearer($c))->getJson('/api/superadmin/users')->assertOk();

        [, $d] = SuperadminToken::mint($op, 'd', 7);
        $op->forceFill(['is_superadmin' => false])->save();
        $this->withHeaders($this->bearer($d))->getJson('/api/superadmin/users')->assertStatus(401);

        $this->withHeaders($this->bearer('sa_'.str_repeat('x', 48)))->getJson('/api/superadmin/users')->assertStatus(401);
    }

    public function test_only_superadmins_manage_tokens_and_lifetimes_are_fixed(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/superadmin/api-tokens', ['name' => 'x', 'days' => 30])->assertStatus(403);

        Sanctum::actingAs($this->operator());
        $this->postJson('/api/superadmin/api-tokens', ['name' => 'x', 'days' => 365])->assertStatus(422);
        $this->postJson('/api/superadmin/api-tokens', ['name' => 'x', 'days' => 7, 'allowed_ips' => ['not-an-ip']])->assertStatus(422);

        $id = $this->postJson('/api/superadmin/api-tokens', ['name' => 'x', 'days' => 7])->json('data.id');
        $this->deleteJson("/api/superadmin/api-tokens/{$id}")->assertOk();
        $this->assertNotNull(SuperadminToken::find($id)->revoked_at);
    }
}
