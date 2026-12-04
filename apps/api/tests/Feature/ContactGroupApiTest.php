<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactGroupApiTest extends TestCase
{
    use RefreshDatabase;

    protected function actingUser(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_groups_crud_with_contact_counts(): void
    {
        $user = $this->actingUser();

        $created = $this->postJson('/api/contact-groups', ['name' => '  FB Leads  '])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'FB Leads');
        $groupId = $created->json('data.id');

        $contact = $user->contacts()->create(['email' => 'ali@example.com']);
        $contact->groups()->attach($groupId);

        $this->getJson('/api/contact-groups')->assertOk()
            ->assertJsonPath('data.0.name', 'FB Leads')
            ->assertJsonPath('data.0.contacts_count', 1);

        $this->patchJson("/api/contact-groups/{$groupId}", ['name' => 'Insta Leads'])
            ->assertOk()->assertJsonPath('data.name', 'Insta Leads');
    }

    public function test_duplicate_group_name_is_rejected(): void
    {
        $user = $this->actingUser();
        $user->contactGroups()->create(['name' => 'FB Leads']);
        $other = $user->contactGroups()->create(['name' => 'Other']);

        $this->postJson('/api/contact-groups', ['name' => 'FB Leads'])->assertStatus(422);
        $this->patchJson("/api/contact-groups/{$other->id}", ['name' => 'FB Leads'])->assertStatus(422);
        // Renaming a group to its own name is fine.
        $this->patchJson("/api/contact-groups/{$other->id}", ['name' => 'Other'])->assertOk();
    }

    public function test_deleting_a_group_detaches_but_keeps_contacts(): void
    {
        $user = $this->actingUser();
        $group = $user->contactGroups()->create(['name' => 'FB Leads']);
        $contact = $user->contacts()->create(['email' => 'ali@example.com']);
        $contact->groups()->attach($group);

        $this->deleteJson("/api/contact-groups/{$group->id}")->assertOk();

        $this->assertDatabaseCount('contact_groups', 0);
        $this->assertDatabaseCount('contact_group_members', 0);
        $this->assertDatabaseHas('contacts', ['email' => 'ali@example.com']);
    }

    public function test_cross_tenant_group_access_is_404(): void
    {
        $this->actingUser();
        $foreign = User::factory()->create()->contactGroups()->create(['name' => 'Not yours']);

        $this->patchJson("/api/contact-groups/{$foreign->id}", ['name' => 'X'])->assertStatus(404);
        $this->deleteJson("/api/contact-groups/{$foreign->id}")->assertStatus(404);
    }
}
