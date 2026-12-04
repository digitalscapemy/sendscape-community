<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstallCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_verified_superadmin_that_owns_its_workspace(): void
    {
        $this->artisan('sendscape:install', [
            '--email' => 'ops@example.com',
            '--name' => 'Ops',
            '--password' => 'correct horse battery',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $user = User::where('email', 'ops@example.com')->firstOrFail();
        $this->assertTrue((bool) $user->is_superadmin);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Membership::where('account_user_id', $user->id)->where('member_user_id', $user->id)->exists());
    }

    public function test_it_is_a_no_op_once_an_operator_exists(): void
    {
        User::factory()->superadmin()->create();

        $this->artisan('sendscape:install', [
            '--email' => 'second@example.com',
            '--password' => 'correct horse battery',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertFalse(User::where('email', 'second@example.com')->exists());
    }

    public function test_it_refuses_a_short_password(): void
    {
        $this->artisan('sendscape:install', [
            '--email' => 'ops@example.com',
            '--password' => 'short',
            '--no-interaction' => true,
        ])->assertFailed();

        $this->assertFalse(User::where('email', 'ops@example.com')->exists());
    }
}
