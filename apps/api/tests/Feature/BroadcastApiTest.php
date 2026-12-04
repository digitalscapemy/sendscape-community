<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BroadcastApiTest extends TestCase
{
    use RefreshDatabase;

    protected function actingUser(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_draft_crud_roundtrip(): void
    {
        $user = $this->actingUser();
        $group = $user->contactGroups()->create(['name' => 'FB Leads']);

        $created = $this->postJson('/api/broadcasts', [
            'subject' => 'Merdeka promo',
            'html' => '<p>Hi</p>',
            'editor_mode' => 'html',
            'audience_type' => 'groups',
            'group_ids' => [$group->id],
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.audience_type', 'groups');
        $id = $created->json('data.id');

        $this->patchJson("/api/broadcasts/{$id}", ['subject' => 'Updated'])
            ->assertOk()->assertJsonPath('data.subject', 'Updated');

        $this->getJson("/api/broadcasts/{$id}")
            ->assertOk()
            ->assertJsonPath('data.group_ids.0', $group->id)
            ->assertJsonPath('data.audience_count', 0)
            ->assertJsonPath('data.scheduled_at', null);

        $this->getJson('/api/broadcasts')->assertOk()->assertJsonPath('total', 1);

        $this->deleteJson("/api/broadcasts/{$id}")->assertOk();
        $this->assertDatabaseCount('broadcasts', 0);
    }

    public function test_a_segment_audience_counts_and_a_foreign_segment_is_dropped(): void
    {
        $user = $this->actingUser();
        $user->contacts()->create(['email' => 'kl@dest.com', 'properties' => ['city' => 'Kuala Lumpur']]);
        $user->contacts()->create(['email' => 'jb@dest.com', 'properties' => ['city' => 'Johor Bahru']]);
        $user->contacts()->create(['email' => 'gone@dest.com', 'properties' => ['city' => 'Kuala Lumpur'], 'unsubscribed_at' => now()]);
        $segment = $user->contactSegments()->create(['name' => 'KL', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'properties.city', 'op' => 'eq', 'value' => 'kuala lumpur']]]]);
        $foreign = User::factory()->create()->contactSegments()->create(['name' => 'X', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'subscribed', 'op' => 'is_subscribed']]]]);

        $this->getJson("/api/broadcasts/audience-count?audience_type=segment&segment_id={$segment->id}")
            ->assertOk()->assertJsonPath('data.count', 1);
        $this->getJson("/api/broadcasts/audience-count?audience_type=segment&segment_id={$foreign->id}")
            ->assertOk()->assertJsonPath('data.count', 0);
        $this->getJson('/api/broadcasts/audience-count?audience_type=segment')
            ->assertOk()->assertJsonPath('data.count', 0);

        $id = $this->postJson('/api/broadcasts', ['subject' => 'S', 'audience_type' => 'segment', 'segment_id' => $foreign->id])
            ->assertStatus(201)->assertJsonPath('data.segment_id', null)->json('data.id');
        $this->patchJson("/api/broadcasts/{$id}", ['segment_id' => $segment->id])
            ->assertOk()->assertJsonPath('data.segment_id', $segment->id);
        $this->getJson("/api/broadcasts/{$id}")->assertOk()->assertJsonPath('data.audience_count', 1);

        // Deleting the segment leaves the broadcast with no audience, never everyone.
        $this->deleteJson("/api/segments/{$segment->id}")->assertOk();
        $this->getJson("/api/broadcasts/{$id}")->assertOk()
            ->assertJsonPath('data.segment_id', null)
            ->assertJsonPath('data.audience_count', 0);
    }

    public function test_non_drafts_cannot_be_edited_or_deleted(): void
    {
        $user = $this->actingUser();
        $broadcast = $user->broadcasts()->create(['subject' => 'Sent one', 'status' => 'sent']);

        $this->patchJson("/api/broadcasts/{$broadcast->id}", ['subject' => 'X'])->assertStatus(409);
        $this->deleteJson("/api/broadcasts/{$broadcast->id}")->assertStatus(409);
    }

    public function test_cross_tenant_access_is_404(): void
    {
        $this->actingUser();
        $foreign = User::factory()->create()->broadcasts()->create(['subject' => 'Other']);

        $this->getJson("/api/broadcasts/{$foreign->id}")->assertStatus(404);
        $this->patchJson("/api/broadcasts/{$foreign->id}", [])->assertStatus(404);
        $this->deleteJson("/api/broadcasts/{$foreign->id}")->assertStatus(404);
        $this->postJson("/api/broadcasts/{$foreign->id}/send")->assertStatus(404);
        $this->getJson("/api/broadcasts/{$foreign->id}/recipients")->assertStatus(404);
        $this->getJson("/api/broadcasts/{$foreign->id}/preview")->assertStatus(404);
        $this->postJson("/api/broadcasts/{$foreign->id}/test")->assertStatus(404);
        $this->postJson("/api/broadcasts/{$foreign->id}/cancel")->assertStatus(404);
    }

    public function test_audience_count_endpoint(): void
    {
        $user = $this->actingUser();
        $group = $user->contactGroups()->create(['name' => 'FB']);
        $inGroup = $user->contacts()->create(['email' => 'a@dest.com']);
        $inGroup->groups()->attach($group);
        $user->contacts()->create(['email' => 'b@dest.com']);
        $user->contacts()->create(['email' => 'gone@dest.com', 'unsubscribed_at' => now()]);

        $this->getJson('/api/broadcasts/audience-count?audience_type=all')
            ->assertOk()->assertJsonPath('data.count', 2);
        $this->getJson("/api/broadcasts/audience-count?audience_type=groups&group_ids[]={$group->id}")
            ->assertOk()->assertJsonPath('data.count', 1);
        $this->getJson('/api/broadcasts/audience-count?audience_type=groups')
            ->assertOk()->assertJsonPath('data.count', 0);
    }

    public function test_foreign_group_ids_are_dropped_on_save(): void
    {
        $this->actingUser();
        $foreignGroup = User::factory()->create()->contactGroups()->create(['name' => 'Not yours']);

        $this->postJson('/api/broadcasts', [
            'audience_type' => 'groups',
            'group_ids' => [$foreignGroup->id],
        ])->assertStatus(201)->assertJsonPath('data.group_ids', []);
    }
}
