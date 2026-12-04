<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Mail\SecurityAlert;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superadmin()->create();
        Sanctum::actingAs($this->admin);
    }

    public function test_admin_can_rename_a_user_and_it_is_audited(): void
    {
        $user = User::factory()->create(['name' => 'Old Name']);

        $this->patchJson("/api/superadmin/users/{$user->id}", ['name' => '  New Name '])
            ->assertOk()
            ->assertJsonPath('data.name', 'New Name');

        $this->assertSame('New Name', $user->fresh()->name);
        $event = SecurityEvent::where('event', 'admin.renamed')->first();
        $this->assertSame(['from' => 'Old Name', 'to' => 'New Name'], $event->meta);
        $this->assertSame('superadmin', $event->actor_type);
    }

    public function test_rename_alongside_limits_still_applies_both(): void
    {
        $user = User::factory()->create(['name' => 'A']);

        $this->patchJson("/api/superadmin/users/{$user->id}", ['name' => 'B', 'daily_limit' => 250])->assertOk();

        $this->assertSame('B', $user->fresh()->name);
        $this->assertSame(250, $user->fresh()->daily_limit);
    }

    public function test_admin_sets_a_password_revokes_sessions_and_alerts_the_customer(): void
    {
        Mail::fake();
        $user = User::factory()->create(['password' => 'oldpassword1']);
        $user->createToken('dashboard');

        $this->putJson("/api/superadmin/users/{$user->id}/password", [
            'password' => 'brandnewpass9',
            'password_confirmation' => 'brandnewpass9',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('brandnewpass9', $user->password));
        $this->assertSame(0, $user->tokens()->count());
        Mail::assertQueued(SecurityAlert::class, fn ($m) => $m->event === 'security.password_changed');
        $this->assertDatabaseHas('security_events', ['event' => 'admin.password_changed', 'user_id' => $user->id]);

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'oldpassword1'])->assertStatus(422);
    }

    public function test_set_password_requires_confirmation_and_length(): void
    {
        $user = User::factory()->create();

        $this->putJson("/api/superadmin/users/{$user->id}/password", [
            'password' => 'short',
            'password_confirmation' => 'other',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_admin_can_send_a_reset_link(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $this->postJson("/api/superadmin/users/{$user->id}/password-reset")
            ->assertOk()
            ->assertJsonPath('data.sent', true);

        Mail::assertQueued(PasswordResetMail::class, fn ($m) => $m->user->is($user));
        $this->assertDatabaseHas('security_events', ['event' => 'admin.password_reset_sent', 'user_id' => $user->id]);
    }

    public function test_suspend_revokes_tokens_and_unsuspend_clears_it(): void
    {
        $user = User::factory()->create();
        $user->createToken('dashboard');

        $this->postJson("/api/superadmin/users/{$user->id}/suspend", ['reason' => 'Fraud'])
            ->assertOk()
            ->assertJsonPath('data.suspended_reason', 'Fraud');

        $this->assertTrue($user->fresh()->isSuspended());
        $this->assertSame(0, $user->tokens()->count());

        $this->postJson("/api/superadmin/users/{$user->id}/unsuspend")
            ->assertOk()
            ->assertJsonPath('data.suspended_at', null);

        $this->assertFalse($user->fresh()->isSuspended());
        $this->assertDatabaseHas('security_events', ['event' => 'admin.suspended', 'user_id' => $user->id]);
        $this->assertDatabaseHas('security_events', ['event' => 'admin.unsuspended', 'user_id' => $user->id]);
    }

    public function test_suspended_filter_on_the_list(): void
    {
        User::factory()->create(['email' => 'fine@example.com']);
        $bad = User::factory()->create(['email' => 'bad@example.com']);
        $bad->forceFill(['suspended_at' => now()])->save();

        $emails = collect($this->getJson('/api/superadmin/users?status=suspended')->assertOk()->json('data'))
            ->pluck('email');

        $this->assertEquals(['bad@example.com'], $emails->all());
    }

    public function test_status_tabs_follow_the_pill_precedence(): void
    {
        User::factory()->create(['email' => 'fine@example.com']);
        User::factory()->create(['email' => 'paused@example.com'])
            ->forceFill(['is_paused' => true])->save();
        User::factory()->create(['email' => 'suspended@example.com'])
            ->forceFill(['suspended_at' => now()])->save();
        User::factory()->create(['email' => 'both@example.com'])
            ->forceFill(['is_paused' => true, 'suspended_at' => now()])->save();

        $tab = fn (string $status) => collect($this->getJson("/api/superadmin/users?status={$status}")->assertOk()->json('data'))
            ->pluck('email')
            ->filter(fn ($e) => str_ends_with($e, '@example.com') && $e !== $this->admin->email)
            ->sort()->values()->all();

        $this->assertEquals(['fine@example.com'], $tab('active'));
        $this->assertEquals(['paused@example.com'], $tab('paused'));
        $this->assertEquals(['both@example.com', 'suspended@example.com'], $tab('suspended'));
    }

    public function test_operator_accounts_and_self_are_protected(): void
    {
        $other = User::factory()->superadmin()->create();

        foreach ([$other, $this->admin] as $target) {
            $this->postJson("/api/superadmin/users/{$target->id}/suspend", ['reason' => 'x'])
                ->assertStatus(422)->assertJsonPath('error', 'protected_account');
            $this->putJson("/api/superadmin/users/{$target->id}/password", [
                'password' => 'whatever123', 'password_confirmation' => 'whatever123',
            ])->assertStatus(422);
            $this->deleteJson("/api/superadmin/users/{$target->id}", ['confirm_email' => $target->email])
                ->assertStatus(422);
        }

        $this->assertFalse($other->fresh()->isSuspended());
    }

    public function test_delete_requires_the_matching_email(): void
    {
        $user = User::factory()->create();

        $this->deleteJson("/api/superadmin/users/{$user->id}", ['confirm_email' => 'wrong@example.com'])
            ->assertStatus(422)->assertJsonPath('error', 'confirmation_mismatch');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_delete_without_ban_purges_and_frees_the_address(): void
    {
        $user = User::factory()->create(['email' => 'gone@example.com']);

        $this->deleteJson("/api/superadmin/users/{$user->id}", ['confirm_email' => 'GONE@example.com'])
            ->assertOk()
            ->assertJsonPath('data.banned', false);

        $this->assertDatabaseMissing('users', ['email' => 'gone@example.com']);
        $this->assertDatabaseCount('banned_emails', 0);
        $this->assertDatabaseHas('security_events', ['event' => 'admin.user_deleted', 'user_id' => null]);
    }

    public function test_regular_user_cannot_reach_the_new_routes(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson("/api/superadmin/users/{$user->id}/suspend", ['reason' => 'x'])->assertStatus(403);
        $this->postJson("/api/superadmin/users/{$user->id}/unsuspend")->assertStatus(403);
        $this->putJson("/api/superadmin/users/{$user->id}/password", [])->assertStatus(403);
        $this->postJson("/api/superadmin/users/{$user->id}/password-reset")->assertStatus(403);
        $this->deleteJson("/api/superadmin/users/{$user->id}", [])->assertStatus(403);
        $this->getJson("/api/superadmin/users/{$user->id}/domains")->assertStatus(403);
        $this->postJson("/api/superadmin/users/{$user->id}/domains", [])->assertStatus(403);
        $this->getJson('/api/superadmin/bans')->assertStatus(403);
        $this->postJson('/api/superadmin/bans', [])->assertStatus(403);
    }
}
