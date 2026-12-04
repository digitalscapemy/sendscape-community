<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactApiTest extends TestCase
{
    use RefreshDatabase;

    protected function actingUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_contact_is_created_normalized_with_token(): void
    {
        $this->actingUser();

        $response = $this->postJson('/api/contacts', [
            'email' => '  Ali@Example.COM ',
            'first_name' => 'Ali',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.email', 'ali@example.com')
            ->assertJsonPath('data.subscribed', true);

        $this->assertDatabaseHas('contacts', ['email' => 'ali@example.com']);
        $this->assertNotEmpty(\App\Models\Contact::first()->unsubscribe_token);
    }

    public function test_duplicate_email_is_rejected_per_user(): void
    {
        $user = $this->actingUser();
        $user->contacts()->create(['email' => 'ali@example.com']);

        $this->postJson('/api/contacts', ['email' => 'ALI@example.com'])
            ->assertStatus(422);

        // ...but another user can hold the same address.
        $other = User::factory()->create();
        $other->contacts()->create(['email' => 'ali@example.com']);
        $this->assertDatabaseCount('contacts', 2);
    }

    public function test_contact_limit_blocks_store(): void
    {
        $user = $this->actingUser();
        $user->forceFill(['contact_limit' => 1])->save();
        $user->contacts()->create(['email' => 'first@example.com']);

        $this->postJson('/api/contacts', ['email' => 'second@example.com'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => "You've reached your contact limit (1). Upgrade your marketing plan to add more contacts."]);
    }

    public function test_update_toggles_subscription_and_syncs_groups(): void
    {
        $user = $this->actingUser();
        $contact = $user->contacts()->create(['email' => 'ali@example.com']);
        $group = $user->contactGroups()->create(['name' => 'FB Leads']);

        $this->patchJson("/api/contacts/{$contact->id}", [
            'subscribed' => false,
            'group_ids' => [$group->id],
        ])->assertOk()->assertJsonPath('data.subscribed', false);

        $this->assertNotNull($contact->fresh()->unsubscribed_at);
        $this->assertSame(1, $contact->groups()->count());

        // Resubscribe clears the timestamp (dashboard-only, deliberate).
        $this->patchJson("/api/contacts/{$contact->id}", ['subscribed' => true])
            ->assertOk()->assertJsonPath('data.subscribed', true);
        $this->assertNull($contact->fresh()->unsubscribed_at);
    }

    public function test_foreign_group_ids_are_silently_dropped(): void
    {
        $user = $this->actingUser();
        $foreignGroup = User::factory()->create()->contactGroups()->create(['name' => 'Not yours']);

        $this->postJson('/api/contacts', [
            'email' => 'ali@example.com',
            'group_ids' => [$foreignGroup->id],
        ])->assertStatus(201);

        $this->assertSame(0, $foreignGroup->contacts()->count());
    }

    public function test_cross_tenant_contact_access_is_404(): void
    {
        $this->actingUser();
        $foreign = User::factory()->create()->contacts()->create(['email' => 'other@example.com']);

        $this->patchJson("/api/contacts/{$foreign->id}", ['first_name' => 'X'])->assertStatus(404);
        $this->deleteJson("/api/contacts/{$foreign->id}")->assertStatus(404);
        $this->assertDatabaseCount('contacts', 1);
    }

    public function test_index_filters_by_search_group_and_status(): void
    {
        $user = $this->actingUser();
        $group = $user->contactGroups()->create(['name' => 'FB Leads']);
        $inGroup = $user->contacts()->create(['email' => 'lead@facebook.com']);
        $inGroup->groups()->attach($group);
        $user->contacts()->create(['email' => 'gone@example.com', 'unsubscribed_at' => now()]);
        $user->contacts()->create(['email' => 'plain@example.com']);

        $this->getJson('/api/contacts?search=facebook')->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/api/contacts?group_id={$group->id}")->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/contacts?status=unsubscribed')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/contacts?status=subscribed')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/contacts')->assertOk()->assertJsonPath('total', 3);
    }

    public function test_guest_is_unauthorized(): void
    {
        $this->getJson('/api/contacts')->assertStatus(401);
    }
}
