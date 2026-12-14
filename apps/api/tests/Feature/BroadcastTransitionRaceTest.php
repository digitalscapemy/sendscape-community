<?php

namespace Tests\Feature;

use App\Contracts\SendGuard;
use App\Http\Controllers\BroadcastController;
use App\Jobs\PrepareBroadcast;
use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * H3 / L18: broadcast status transitions are conditional. A PATCH that lands
 * while POST /send is running its preflight can never change what goes out,
 * a PATCH after the claim is a 409, and a cancel racing the dispatcher can
 * never turn a sending broadcast back into an editable draft.
 */
class BroadcastTransitionRaceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        $this->user->contacts()->create(['email' => 'a@dest.com']);
        Sanctum::actingAs($this->user);
    }

    protected function draft(array $over = []): Broadcast
    {
        return $this->user->broadcasts()->create(array_merge([
            'from_address' => 'news@example.com',
            'from_name' => 'Example',
            'subject' => 'Hello',
            'html' => '<p>Clean</p>',
            'editor_mode' => 'rich',
            'audience_type' => 'all',
        ], $over));
    }

    /** Runs $during inside the send-click preflight's content scan - the race window. */
    protected function duringPreflight(callable $during): void
    {
        $inner = app(SendGuard::class);
        $this->app->instance(SendGuard::class, new class($inner, $during) implements SendGuard
        {
            private bool $fired = false;

            public function __construct(private SendGuard $inner, private $during) {}

            public function assertSendable(User $user, string $from, ?string $fromName, ?string $subject, ?string $html, ?string $text, array $context = []): void
            {
                $this->inner->assertSendable($user, $from, $fromName, $subject, $html, $text, $context);
                if (! $this->fired && ($context['channel'] ?? null) === 'broadcast') {
                    $this->fired = true;
                    ($this->during)();
                }
            }

            public function assertRawSendable(User $user, string $from, string $raw, array $context = []): void
            {
                $this->inner->assertRawSendable($user, $from, $raw, $context);
            }

            public function assertSender(User $user, string $from, ?string $fromName, array $context = []): void
            {
                $this->inner->assertSender($user, $from, $fromName, $context);
            }

            public function assertDomain(User $owner, string $domain): void
            {
                $this->inner->assertDomain($owner, $domain);
            }

            public function presentDomain(Domain $domain): ?array
            {
                return $this->inner->presentDomain($domain);
            }
        });
    }

    public function test_an_edit_landing_during_the_preflight_stops_the_send(): void
    {
        $broadcast = $this->draft();

        // The concurrent PATCH: unscanned html and a foreign From.
        $this->duringPreflight(fn () => Broadcast::whereKey($broadcast->id)->update([
            'html' => '<p>Unscanned phishing</p>',
            'from_address' => 'ceo@victim.com',
        ]));

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertStatus(409);

        $this->assertSame('draft', $broadcast->fresh()->status);
        Queue::assertNotPushed(PrepareBroadcast::class);
    }

    public function test_a_group_change_during_the_preflight_stops_the_send(): void
    {
        $group = $this->user->contactGroups()->create(['name' => 'Big list']);
        $broadcast = $this->draft();

        $this->duringPreflight(fn () => $broadcast->groups()->sync([$group->id]));

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertStatus(409);
        $this->assertSame('draft', $broadcast->fresh()->status);
    }

    public function test_the_same_applies_to_scheduling(): void
    {
        $broadcast = $this->draft();
        $this->duringPreflight(fn () => Broadcast::whereKey($broadcast->id)->update(['subject' => 'Changed']));

        $this->postJson("/api/broadcasts/{$broadcast->id}/send", [
            'scheduled_at' => now()->addHour()->format('Y-m-d\TH:i'),
            'timezone' => config('app.timezone'),
        ])->assertStatus(409);

        $this->assertSame('draft', $broadcast->fresh()->status);
    }

    public function test_a_send_that_lost_to_another_transition_is_a_409(): void
    {
        $broadcast = $this->draft();
        $this->duringPreflight(fn () => Broadcast::whereKey($broadcast->id)->update(['status' => 'sending']));

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertStatus(409);
        Queue::assertNotPushed(PrepareBroadcast::class);
    }

    public function test_an_unraced_send_still_starts(): void
    {
        $broadcast = $this->draft();

        $this->postJson("/api/broadcasts/{$broadcast->id}/send")->assertOk()->assertJsonPath('data.status', 'sending');
        Queue::assertPushed(PrepareBroadcast::class);
    }

    public function test_patch_only_writes_while_the_row_is_still_a_draft(): void
    {
        $broadcast = $this->draft();
        // Route binding loads a draft; by the time the write runs it is sending.
        Broadcast::whereKey($broadcast->id)->update(['status' => 'sending']);
        $stale = $broadcast; // still says draft in memory

        $this->assertTrue($stale->isDraft());
        $controller = app(BroadcastController::class);
        $request = Request::create("/api/broadcasts/{$broadcast->id}", 'PATCH', ['html' => '<p>late</p>']);
        $request->setUserResolver(fn () => $this->user);

        try {
            $controller->update($request, $stale);
            $this->fail('expected a 409');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertSame('<p>Clean</p>', $broadcast->fresh()->html);
    }

    public function test_patch_on_a_draft_still_works(): void
    {
        $broadcast = $this->draft();

        $this->patchJson("/api/broadcasts/{$broadcast->id}", ['subject' => 'New'])->assertOk()->assertJsonPath('data.subject', 'New');
    }

    public function test_cancel_cannot_turn_a_started_broadcast_back_into_a_draft(): void
    {
        $broadcast = $this->draft();
        $broadcast->forceFill(['status' => 'scheduled', 'scheduled_at' => now()->addHour()])->save();

        $stale = Broadcast::find($broadcast->id); // loaded as scheduled
        Broadcast::whereKey($broadcast->id)->update(['status' => 'sending']); // the dispatcher won

        $controller = app(BroadcastController::class);
        $request = Request::create("/api/broadcasts/{$broadcast->id}/cancel", 'POST');
        $request->setUserResolver(fn () => $this->user);

        try {
            $controller->cancel($request, $stale);
            $this->fail('expected a 409');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertSame('sending', $broadcast->fresh()->status);
    }

    public function test_cancel_of_a_scheduled_broadcast_still_works(): void
    {
        $broadcast = $this->draft();
        $broadcast->forceFill(['status' => 'scheduled', 'scheduled_at' => now()->addHour()])->save();

        $this->postJson("/api/broadcasts/{$broadcast->id}/cancel")->assertOk()->assertJsonPath('data.status', 'draft');
    }
}
