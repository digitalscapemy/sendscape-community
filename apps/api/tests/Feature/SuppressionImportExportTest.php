<?php

namespace Tests\Feature;

use App\Models\Suppression;
use App\Models\User;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuppressionImportExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_counts_imported_duplicates_and_invalid_and_emits_created_events(): void
    {
        $user = User::factory()->create();
        Suppression::create(['user_id' => $user->id, 'address' => 'already@dest.com', 'reason' => 'bounce']);
        $spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = $event;
            }
        };
        $this->app->instance(WebhookDispatcher::class, $spy);
        Sanctum::actingAs($user);

        $this->postJson('/api/suppressions/import', ['addresses' => [
            'New@Dest.com', ' new@dest.com ', 'second@dest.com', 'already@dest.com', 'not-an-email',
        ]])->assertOk()->assertJsonPath('data', ['imported' => 2, 'duplicates' => 1, 'invalid' => 1]);

        $this->assertSame(3, $user->suppressions()->count());
        $this->assertDatabaseHas('suppressions', ['address' => 'new@dest.com', 'reason' => 'manual']);
        $this->assertSame(['suppression.created', 'suppression.created'], $spy->events);

        $this->postJson('/api/suppressions/import', ['addresses' => array_fill(0, 501, 'a@b.com')])
            ->assertStatus(422)->assertJsonValidationErrors(['addresses']);
    }

    public function test_export_lists_the_accounts_suppressions_newest_first(): void
    {
        $user = User::factory()->create();
        Suppression::create(['user_id' => $user->id, 'address' => 'old@dest.com', 'reason' => 'bounce', 'detail' => 'smtp; 550']);
        Suppression::create(['user_id' => $user->id, 'address' => 'new@dest.com', 'reason' => 'manual']);
        Suppression::create(['user_id' => User::factory()->create()->id, 'address' => 'theirs@dest.com', 'reason' => 'manual']);
        Sanctum::actingAs($user);

        $rows = array_map('str_getcsv', explode("\n", trim($this->get('/api/suppressions/export.csv')->assertOk()->streamedContent())));

        $this->assertSame(['address', 'reason', 'detail', 'created_at'], $rows[0]);
        $this->assertSame('new@dest.com', $rows[1][0]);
        $this->assertSame(['old@dest.com', 'bounce', 'smtp; 550'], array_slice($rows[2], 0, 3));
        $this->assertCount(3, $rows);
    }
}
