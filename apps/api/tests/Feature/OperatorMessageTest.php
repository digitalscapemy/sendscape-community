<?php

namespace Tests\Feature;

use App\Mail\OperatorMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** An operator emails a customer personally (a warning in their own words). */
class OperatorMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_a_superadmin_sends_a_personal_warning(): void
    {
        $user = User::factory()->create(['name' => 'Aina']);
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/message", [
            'subject' => 'Your complaint rate needs attention',
            'message' => "Hi,\nwe saw 4 complaints today.\n\nPlease clean your list <script>x</script>.",
        ])->assertOk()->assertJsonPath('data.sent', true);

        Mail::assertQueued(OperatorMessage::class, function (OperatorMessage $m) use ($user) {
            $r = $m->renderTemplate();

            return $m->hasTo($user->email)
                && $r['subject'] === 'Your complaint rate needs attention'
                && str_contains($r['body'], 'we saw 4 complaints today.')
                && str_contains($r['body'], '<br>')
                && str_contains($r['body'], '&lt;script&gt;')
                && ! str_contains($r['body'], '<script>')
                && str_contains($r['body'], 'Warning from Trust');
        });

        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'event' => 'admin.message_sent']);
    }

    public function test_a_plain_notice_has_no_warning_label(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->postJson("/api/superadmin/users/{$user->id}/message", [
            'subject' => 'Quick question', 'message' => 'What do you send?', 'warning' => false,
        ])->assertOk();

        Mail::assertQueued(OperatorMessage::class, fn (OperatorMessage $m) => ! str_contains($m->renderTemplate()['body'], 'Warning from Trust'));
    }

    public function test_subject_and_message_are_required_and_customers_cannot_send(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/superadmin/users/{$user->id}/message", ['subject' => 'x', 'message' => 'y'])->assertForbidden();

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->postJson("/api/superadmin/users/{$user->id}/message", [])->assertUnprocessable()
            ->assertJsonValidationErrors(['subject', 'message']);
        Mail::assertNothingQueued();
    }
}
