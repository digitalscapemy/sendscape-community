<?php

namespace Tests\Feature;

use App\Models\Suppression;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnsubscribeApiTest extends TestCase
{
    use RefreshDatabase;

    protected function contact(): \App\Models\Contact
    {
        return User::factory()->create()->contacts()->create(['email' => 'ali@example.com']);
    }

    public function test_show_returns_masked_email_and_state(): void
    {
        $contact = $this->contact();

        $this->getJson("/api/unsubscribe/{$contact->unsubscribe_token}")
            ->assertOk()
            ->assertJsonPath('data.unsubscribed', false)
            ->assertJsonPath('data.email', 'al*@example.com');
    }

    public function test_post_unsubscribes_idempotently_without_suppression(): void
    {
        $contact = $this->contact();

        $this->postJson("/api/unsubscribe/{$contact->unsubscribe_token}")->assertOk();
        $firstAt = $contact->fresh()->unsubscribed_at;
        $this->assertNotNull($firstAt);

        // Replay never moves the timestamp.
        $this->travel(1)->hours();
        $this->postJson("/api/unsubscribe/{$contact->unsubscribe_token}")->assertOk();
        $this->assertTrue($contact->fresh()->unsubscribed_at->equalTo($firstAt));

        // Marketing unsubscribe must NEVER suppress transactional mail.
        $this->assertDatabaseCount('suppressions', 0);
        $this->assertFalse(Suppression::isSuppressedFor($contact->user, $contact->email));
    }

    public function test_one_click_post_unsubscribes(): void
    {
        $contact = $this->contact();

        // Mail providers POST RFC 8058 form data, not JSON.
        $this->post("/api/unsubscribe/{$contact->unsubscribe_token}/one-click", [
            'List-Unsubscribe' => 'One-Click',
        ])->assertOk();

        $this->assertNotNull($contact->fresh()->unsubscribed_at);
    }

    public function test_one_click_get_redirects_to_frontend_page(): void
    {
        $contact = $this->contact();
        config(['app.frontend_url' => 'https://sendscape.ai']);

        $this->get("/api/unsubscribe/{$contact->unsubscribe_token}/one-click")
            ->assertRedirect("https://sendscape.ai/unsubscribe/{$contact->unsubscribe_token}");

        // A GET (link preview, scanner) must never unsubscribe by itself.
        $this->assertNull($contact->fresh()->unsubscribed_at);
    }

    public function test_unknown_token_is_404(): void
    {
        $this->getJson('/api/unsubscribe/nope')->assertStatus(404);
        $this->postJson('/api/unsubscribe/nope')->assertStatus(404);
        $this->post('/api/unsubscribe/nope/one-click')->assertStatus(404);
    }
}
