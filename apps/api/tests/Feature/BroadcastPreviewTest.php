<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\Membership;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BroadcastPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function userWithDraft(): array
    {
        $user = User::factory()->create(['name' => 'alpha']);
        Membership::createOwner($user);
        Domain::create(['user_id' => $user->id, 'domain' => 'example.com', 'verification_status' => 'verified', 'dkim_status' => 'success', 'sending_enabled' => true]);
        $broadcast = $user->broadcasts()->create([
            'from_address' => 'news@example.com', 'subject' => 'Hi {{first_name|there}} {{city|nowhere}}',
            'html' => '<p>Hello {{first_name|friend}} <b>{{nickname}}</b></p>', 'editor_mode' => 'rich', 'audience_type' => 'all',
        ]);
        Sanctum::actingAs($user);

        return [$user, $broadcast];
    }

    public function test_preview_renders_for_the_given_contact_the_first_audience_contact_or_fallbacks(): void
    {
        [$user, $broadcast] = $this->userWithDraft();

        $empty = $this->getJson("/api/broadcasts/{$broadcast->id}/preview")->assertOk()->json('data');
        $this->assertSame('Hi there nowhere', $empty['subject']);
        $this->assertStringContainsString('Hello friend <b></b>', $empty['html']);
        $this->assertNull($empty['sample']);
        $this->assertSame(['city', 'nickname'], $empty['unknown_tags']);
        $this->assertStringContainsString('/unsubscribe/test', $empty['html']);

        $ana = $user->contacts()->create(['email' => 'ana@dest.com', 'first_name' => 'Ana']);
        $bob = $user->contacts()->create(['email' => 'bob@dest.com', 'first_name' => 'Bob']);

        $first = $this->getJson("/api/broadcasts/{$broadcast->id}/preview")->assertOk()->json('data');
        $this->assertSame('Hi Ana nowhere', $first['subject']);
        $this->assertSame(['id' => $ana->id, 'email' => 'ana@dest.com'], $first['sample']);
        $this->assertStringContainsString("/unsubscribe/{$ana->unsubscribe_token}", $first['html']);

        $chosen = $this->getJson("/api/broadcasts/{$broadcast->id}/preview?contact_id={$bob->id}")->assertOk()->json('data');
        $this->assertSame('Hi Bob nowhere', $chosen['subject']);
        $this->assertStringContainsString('You received this email because', $chosen['html'], 'rich mode keeps the automatic footer');

        $foreign = User::factory()->create()->contacts()->create(['email' => 'x@dest.com']);
        $this->getJson("/api/broadcasts/{$broadcast->id}/preview?contact_id={$foreign->id}")->assertStatus(404);
    }

    public function test_a_viewer_cannot_preview(): void
    {
        [$user, $broadcast] = $this->userWithDraft();
        $viewer = User::factory()->create(['name' => 'gamma']);
        Membership::createOwner($viewer);
        $seat = new Membership;
        $seat->forceFill(['account_user_id' => $user->id, 'member_user_id' => $viewer->id, 'role' => Roles::VIEWER, 'status' => Membership::STATUS_ACTIVE, 'accepted_at' => now()])->save();
        Sanctum::actingAs($viewer);

        $this->withHeaders(['X-Sendscape-Account' => (string) $user->id])->getJson("/api/broadcasts/{$broadcast->id}/preview")->assertForbidden();
        $this->withHeaders(['X-Sendscape-Account' => (string) $user->id])->postJson("/api/broadcasts/{$broadcast->id}/test")->assertForbidden();
    }
}
