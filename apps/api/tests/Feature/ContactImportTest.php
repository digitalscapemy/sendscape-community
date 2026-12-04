<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactImportTest extends TestCase
{
    use RefreshDatabase;

    protected function actingUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_import_reports_all_outcome_buckets(): void
    {
        $user = $this->actingUser();
        $user->contacts()->create(['email' => 'existing@example.com']);

        $response = $this->postJson('/api/contacts/import', ['contacts' => [
            ['email' => 'NEW@Example.com', 'first_name' => 'New'],
            ['email' => 'new@example.com'],          // payload-internal dupe collapses
            ['email' => 'existing@example.com'],     // pre-existing => duplicate
            ['email' => 'not-an-email'],             // invalid
            ['email' => 'second@example.com'],
        ]]);

        $response->assertOk()->assertJson(['data' => [
            'imported' => 2,
            'duplicates' => 1,
            'invalid' => 1,
            'skipped_over_limit' => 0,
        ]]);

        $this->assertDatabaseHas('contacts', ['email' => 'new@example.com', 'first_name' => 'New']);
        // Bulk path must still stamp unsubscribe tokens (no model events fire).
        $this->assertTrue($user->contacts()->get()->every(fn ($c) => ! empty($c->unsubscribe_token)));
    }

    public function test_import_is_partial_at_the_contact_cap(): void
    {
        $user = $this->actingUser();
        $user->forceFill(['contact_limit' => 2])->save();
        $user->contacts()->create(['email' => 'existing@example.com']);

        $this->postJson('/api/contacts/import', ['contacts' => [
            ['email' => 'a@example.com'],
            ['email' => 'b@example.com'],
        ]])->assertOk()->assertJson(['data' => [
            'imported' => 1,
            'skipped_over_limit' => 1,
        ]]);

        $this->assertSame(2, $user->contacts()->count());
    }

    public function test_import_attaches_groups_to_new_and_existing_matches(): void
    {
        $user = $this->actingUser();
        $group = $user->contactGroups()->create(['name' => 'FB Leads']);
        $existing = $user->contacts()->create(['email' => 'existing@example.com']);

        $this->postJson('/api/contacts/import', [
            'contacts' => [
                ['email' => 'fresh@example.com'],
                ['email' => 'existing@example.com'],
            ],
            'group_ids' => [$group->id],
        ])->assertOk();

        // Importing a CSV into a group tags pre-existing duplicates too.
        $this->assertSame(2, $group->contacts()->count());
        $this->assertTrue($existing->groups()->where('contact_groups.id', $group->id)->exists());
    }

    public function test_import_rejects_oversized_payloads(): void
    {
        $this->actingUser();

        $rows = array_map(fn ($i) => ['email' => "user{$i}@example.com"], range(1, 501));

        $this->postJson('/api/contacts/import', ['contacts' => $rows])->assertStatus(422);
    }

    public function test_reimport_is_idempotent(): void
    {
        $user = $this->actingUser();
        $payload = ['contacts' => [['email' => 'a@example.com'], ['email' => 'b@example.com']]];

        $this->postJson('/api/contacts/import', $payload)->assertOk()
            ->assertJsonPath('data.imported', 2);
        $this->postJson('/api/contacts/import', $payload)->assertOk()
            ->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.duplicates', 2);

        $this->assertSame(2, $user->contacts()->count());
    }
}
