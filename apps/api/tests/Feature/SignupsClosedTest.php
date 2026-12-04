<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignupsClosedTest extends TestCase
{
    use RefreshDatabase;

    private function register(string $email)
    {
        return $this->postJson('/api/auth/register', [
            'name' => 'Ana',
            'email' => $email,
            'password' => 'password123',
            'accept_terms' => true,
        ]);
    }

    public function test_signups_are_open_by_default(): void
    {
        $this->getJson('/api/auth/config')->assertJsonPath('signups', true);
        $this->register('ana@example.com')->assertCreated();
    }

    public function test_closed_signups_refuse_a_stranger(): void
    {
        config(['security.signups_enabled' => false]);

        $this->getJson('/api/auth/config')->assertJsonPath('signups', false);
        $this->register('ana@example.com')->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertFalse(User::where('email', 'ana@example.com')->exists());
    }

    public function test_closed_signups_still_admit_an_invited_person(): void
    {
        config(['security.signups_enabled' => false]);
        $owner = User::factory()->create();
        Invitation::mint($owner, 'ana@example.com', 'member', $owner);

        $this->register('ana@example.com')->assertCreated();
    }
}
