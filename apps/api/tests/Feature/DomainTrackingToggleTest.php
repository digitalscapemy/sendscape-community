<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\Membership;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DomainTrackingToggleTest extends TestCase
{
    use RefreshDatabase;

    protected function domainFor(User $user, string $name = 'example.com'): Domain
    {
        return Domain::create([
            'user_id' => $user->id, 'domain' => $name, 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    public function test_the_owner_toggles_tracking_and_nothing_else(): void
    {
        $user = User::factory()->create();
        $domain = $this->domainFor($user);
        Sanctum::actingAs($user);

        $listed = $this->getJson('/api/domains')->assertOk()->json('data.0');
        $this->assertFalse($listed['track_opens']);
        $this->assertFalse($listed['track_clicks']);

        $this->patchJson("/api/domains/{$domain->id}", ['track_opens' => true, 'sending_enabled' => false, 'domain' => 'evil.com'])
            ->assertOk()
            ->assertJsonPath('data.track_opens', true)
            ->assertJsonPath('data.track_clicks', false)
            ->assertJsonPath('data.sending_enabled', true)
            ->assertJsonPath('data.domain', 'example.com');

        $this->patchJson("/api/domains/{$domain->id}", ['track_clicks' => true])->assertOk()->assertJsonPath('data.track_clicks', true);
        $this->patchJson("/api/domains/{$domain->id}", ['track_opens' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors(['track_opens']);

        $fresh = $domain->fresh();
        $this->assertTrue($fresh->track_opens);
        $this->assertTrue($fresh->track_clicks);
        $this->assertTrue($fresh->sending_enabled);
    }

    public function test_strangers_and_viewers_cannot_toggle(): void
    {
        $owner = User::factory()->create(['name' => 'alpha']);
        Membership::createOwner($owner);
        $domain = $this->domainFor($owner);

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/domains/{$domain->id}", ['track_opens' => true])->assertNotFound();

        $viewer = User::factory()->create(['name' => 'gamma']);
        Membership::createOwner($viewer);
        $seat = new Membership;
        $seat->forceFill([
            'account_user_id' => $owner->id, 'member_user_id' => $viewer->id,
            'role' => Roles::VIEWER, 'status' => Membership::STATUS_ACTIVE, 'accepted_at' => now(),
        ])->save();
        Sanctum::actingAs($viewer);

        $this->withHeaders(['X-Sendscape-Account' => (string) $owner->id])->getJson("/api/domains/{$domain->id}")->assertOk()->assertJsonPath('data.track_opens', false);
        $this->withHeaders(['X-Sendscape-Account' => (string) $owner->id])->patchJson("/api/domains/{$domain->id}", ['track_opens' => true])->assertForbidden();

        $this->assertFalse($domain->fresh()->track_opens);
    }
}
