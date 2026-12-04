<?php

namespace Tests\Feature;

use App\Models\ContactSegment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactSegmentApiTest extends TestCase
{
    use RefreshDatabase;

    protected function actingUser(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    protected function rules(array ...$conditions): array
    {
        return ['match' => 'all', 'conditions' => $conditions];
    }

    public function test_crud_roundtrip_with_a_live_count(): void
    {
        $user = $this->actingUser();
        $user->contacts()->create(['email' => 'a@dest.com', 'properties' => ['city' => 'KL']]);
        $user->contacts()->create(['email' => 'b@dest.com', 'properties' => ['city' => 'JB']]);
        $user->contacts()->create(['email' => 'c@dest.com', 'properties' => ['city' => 'KL'], 'unsubscribed_at' => now()]);

        $rules = $this->rules(['field' => 'properties.city', 'op' => 'eq', 'value' => 'KL ']);
        $this->postJson('/api/segments/count', ['rules' => $rules])
            ->assertOk()->assertJsonPath('data.count', 2)->assertJsonPath('data.subscribed', 1);

        $id = $this->postJson('/api/segments', ['name' => ' KL folks ', 'rules' => $rules])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'KL folks')
            ->assertJsonPath('data.contacts_count', 2)
            ->assertJsonPath('data.rules.conditions.0.value', 'KL')
            ->json('data.id');

        $this->getJson('/api/segments')->assertOk()->assertJsonPath('data.0.name', 'KL folks');

        $this->patchJson("/api/segments/{$id}", ['rules' => $this->rules(['field' => 'properties.city', 'op' => 'neq', 'value' => 'kl'])])
            ->assertOk()->assertJsonPath('data.contacts_count', 1)->assertJsonPath('data.name', 'KL folks');
        $this->patchJson("/api/segments/{$id}", ['name' => 'Not KL'])->assertOk()->assertJsonPath('data.name', 'Not KL');

        $this->deleteJson("/api/segments/{$id}")->assertOk();
        $this->assertDatabaseCount('contact_segments', 0);
    }

    public function test_names_are_unique_per_account_and_capped_at_fifty(): void
    {
        $user = $this->actingUser();
        $rules = $this->rules(['field' => 'subscribed', 'op' => 'is_subscribed']);

        $this->postJson('/api/segments', ['name' => 'VIP', 'rules' => $rules])->assertStatus(201);
        $this->postJson('/api/segments', ['name' => 'VIP', 'rules' => $rules])->assertStatus(422);
        $other = $this->postJson('/api/segments', ['name' => 'Other', 'rules' => $rules])->assertStatus(201)->json('data.id');
        $this->patchJson("/api/segments/{$other}", ['name' => 'VIP'])->assertStatus(422);

        for ($i = $user->contactSegments()->count(); $i < 50; $i++) {
            ContactSegment::create(['user_id' => $user->id, 'name' => "seg {$i}", 'rules' => $rules]);
        }
        $this->postJson('/api/segments', ['name' => 'One more', 'rules' => $rules])->assertStatus(422)
            ->assertJsonFragment(['message' => 'You can have up to 50 segments. Delete one to add another.']);
    }

    public function test_rules_are_validated_with_readable_messages(): void
    {
        $user = $this->actingUser();
        $group = $user->contactGroups()->create(['name' => 'G']);
        $foreignGroup = User::factory()->create()->contactGroups()->create(['name' => 'F']);
        $post = fn (array $rules) => $this->postJson('/api/segments', ['name' => 'S', 'rules' => $rules]);

        $post(['match' => 'all', 'conditions' => []])->assertStatus(422)->assertJsonPath('errors.rules.0', 'Add at least one condition.');
        $post(['match' => 'some', 'conditions' => [['field' => 'email', 'op' => 'eq', 'value' => 'a']]])->assertStatus(422)
            ->assertJsonPath('errors.rules.0', 'match must be "all" or "any".');
        $post($this->rules(['field' => 'phone', 'op' => 'eq', 'value' => 'a']))->assertStatus(422)
            ->assertJsonPath('errors.rules.0', 'Condition 1: unknown field "phone".');
        $post($this->rules(['field' => 'properties.City', 'op' => 'eq', 'value' => 'a']))->assertStatus(422);
        $post($this->rules(['field' => 'properties.first_name', 'op' => 'eq', 'value' => 'a']))->assertStatus(422);
        $post($this->rules(['field' => 'email', 'op' => 'in_group', 'value' => $group->id]))->assertStatus(422)
            ->assertJsonPath('errors.rules.0', 'Condition 1: "in_group" cannot be used with email.');
        $post($this->rules(['field' => 'email', 'op' => 'eq']))->assertStatus(422)
            ->assertJsonPath('errors.rules.0', 'Condition 1 needs a value.');
        $post($this->rules(['field' => 'group', 'op' => 'in_group', 'value' => $foreignGroup->id]))->assertStatus(422)
            ->assertJsonPath('errors.rules.0', 'Condition 1: choose one of your groups.');
        $post($this->rules(['field' => 'group', 'op' => 'in_group', 'value' => $group->id]))->assertStatus(201);

        $eleven = array_fill(0, 11, ['field' => 'subscribed', 'op' => 'is_subscribed']);
        $this->postJson('/api/segments', ['name' => 'Big', 'rules' => ['match' => 'any', 'conditions' => $eleven]])->assertStatus(422)
            ->assertJsonPath('errors.rules.0', 'A segment may have at most 10 conditions.');
    }

    public function test_cross_tenant_access_is_404(): void
    {
        $this->actingUser();
        $foreign = User::factory()->create()->contactSegments()->create(['name' => 'X', 'rules' => $this->rules(['field' => 'subscribed', 'op' => 'is_subscribed'])]);

        $this->patchJson("/api/segments/{$foreign->id}", ['name' => 'Y'])->assertStatus(404);
        $this->deleteJson("/api/segments/{$foreign->id}")->assertStatus(404);
        $this->getJson('/api/segments')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('contact_segments', ['id' => $foreign->id, 'name' => 'X']);
    }
}
