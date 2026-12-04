<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromoteUserCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_promote_sets_flag(): void
    {
        $user = User::factory()->create();

        $this->artisan('user:promote', ['email' => $user->email])->assertSuccessful();

        $this->assertTrue($user->refresh()->is_superadmin);
    }

    public function test_demote_clears_flag(): void
    {
        $user = User::factory()->superadmin()->create();

        $this->artisan('user:promote', ['email' => $user->email, '--demote' => true])->assertSuccessful();

        $this->assertFalse($user->refresh()->is_superadmin);
    }

    public function test_unknown_email_fails(): void
    {
        $this->artisan('user:promote', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
