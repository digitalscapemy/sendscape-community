<?php

namespace Tests\Feature;

use App\Models\Appeal;
use App\Models\Membership;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SuppressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Superadmin per-account report: how often paused, and how each pause ended. */
class UserRestrictionHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_it_counts_pauses_and_splits_appeal_operator_and_open(): void
    {
        $user = User::factory()->create();
        Membership::createOwner($user);
        $admin = User::factory()->superadmin()->create(['name' => 'Ops Person']);
        $pauses = app(SuppressionService::class);

        // 1: lifted by an operator.
        $pauses->pause($user, 'First.');
        Sanctum::actingAs($admin);
        $this->postJson("/api/superadmin/users/{$user->id}/unpause")->assertOk();

        // 2: lifted by an approved appeal.
        $pauses->pause($user->fresh(), 'Second.');
        $r = $user->restrictions()->whereNull('lifted_at')->sole();
        Sanctum::actingAs($user);
        $this->postJson('/api/appeals', [
            'restriction_id' => $r->id,
            'cause' => 'We imported an old 2019 list by mistake. It has been deleted and we now use double opt-in.',
            'remediation' => ['removed_bounced'],
            'accept_policy' => true,
        ])->assertCreated();
        Sanctum::actingAs($admin);
        $this->postJson('/api/superadmin/appeals/'.Appeal::sole()->id.'/approve', [])->assertOk();

        // 3: still open.
        $pauses->pause($user->fresh(), 'Third.');

        $res = $this->getJson("/api/superadmin/users/{$user->id}/restrictions")->assertOk();

        $res->assertJsonPath('data.summary.pause.total', 3)
            ->assertJsonPath('data.summary.pause.open', 1)
            ->assertJsonPath('data.summary.pause.lifted_by_operator', 1)
            ->assertJsonPath('data.summary.pause.lifted_by_appeal', 1)
            ->assertJsonPath('data.summary.pause.lifted_automatically', 0)
            ->assertJsonPath('data.summary.appeals.approved', 1)
            ->assertJsonCount(3, 'data.items')
            // Newest first.
            ->assertJsonPath('data.items.0.reason', 'Third.')
            ->assertJsonPath('data.items.0.lifted_via', null)
            ->assertJsonPath('data.items.1.lifted_via', 'appeal')
            ->assertJsonPath('data.items.2.lifted_via', 'operator')
            ->assertJsonPath('data.items.2.lifted_by.name', 'Ops Person');
    }

    public function test_the_operator_sees_the_customers_live_health_with_a_history_range(): void
    {
        $user = User::factory()->create();
        SendLog::create([
            'user_id' => $user->id, 'from_address' => 'hi@acme.test', 'to_address' => 'a@x.test',
            'subject' => 'Hi', 'channel' => 'api', 'status' => 'complained',
        ]);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $res = $this->getJson("/api/superadmin/users/{$user->id}/health?days=90")->assertOk();
        $res->assertJsonPath('data.series_days', 90)
            ->assertJsonCount(90, 'data.series')
            ->assertJsonPath('data.series.89.complaints', 1)
            ->assertJsonCount(4, 'data.metrics')
            ->assertJsonStructure(['data' => ['status', 'score', 'signals', 'volume', 'thresholds']]);

        $this->getJson("/api/superadmin/users/{$user->id}/health")->assertJsonCount(30, 'data.series');
        $this->getJson("/api/superadmin/users/{$user->id}/health?days=5")->assertUnprocessable();
    }

    public function test_customers_cannot_read_it(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson("/api/superadmin/users/{$user->id}/restrictions")->assertForbidden();
        $this->getJson("/api/superadmin/users/{$user->id}/health")->assertForbidden();
    }
}
