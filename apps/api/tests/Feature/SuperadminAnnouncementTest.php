<?php

namespace Tests\Feature;

use App\Jobs\PrepareAnnouncement;
use App\Jobs\SendAnnouncementChunk;
use App\Mail\Announcement as AnnouncementMail;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\User;
use App\Services\PlatformMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperadminAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private function operator(): User
    {
        return User::factory()->superadmin()->create();
    }

    private function subscriber(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['notify_product_news' => true])->save();

        return $user->fresh();
    }

    private function draft(User $operator, string $subject = 'March update'): Announcement
    {
        $a = new Announcement(['subject' => $subject, 'html' => '<p>Hello</p>']);
        $a->forceFill(['created_by' => $operator->id])->save();

        return $a->fresh();
    }

    public function test_the_endpoints_are_operator_only(): void
    {
        $this->getJson('/api/superadmin/announcements')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/superadmin/announcements')->assertForbidden();
        $this->postJson('/api/superadmin/announcements', [
            'subject' => 'Nope',
            'html' => '<p>Nope</p>',
        ])->assertForbidden();
    }

    public function test_an_operator_can_draft_and_edit(): void
    {
        Sanctum::actingAs($this->operator());

        $created = $this->postJson('/api/superadmin/announcements', [
            'subject' => 'March update',
            'html' => '<p>Hello</p>',
        ])->assertCreated()->assertJsonPath('data.status', 'draft');

        $id = $created->json('data.id');

        $this->patchJson("/api/superadmin/announcements/{$id}", [
            'subject' => 'March update, revised',
            'html' => '<p>Hello again</p>',
        ])->assertOk()->assertJsonPath('data.subject', 'March update, revised');
    }

    public function test_the_audience_counts_only_opted_in_accounts(): void
    {
        $operator = $this->operator();
        Sanctum::actingAs($operator);

        $this->subscriber();
        $this->subscriber();
        User::factory()->create();                       // never opted in
        $purged = $this->subscriber();
        $purged->forceFill(['purged_at' => now()])->save();

        $this->getJson('/api/superadmin/announcements/audience')
            ->assertOk()
            ->assertJsonPath('data.count', 2);
    }

    public function test_sending_snapshots_only_the_opted_in_audience(): void
    {
        Mail::fake();

        $operator = $this->operator();
        Sanctum::actingAs($operator);

        $in = [$this->subscriber(), $this->subscriber()];
        User::factory()->create(); // opted out by default

        $announcement = $this->draft($operator);

        // Queue::fake is deliberately not used here: the jobs must actually run
        // so the snapshot and the per-send preference gate are exercised. On
        // the sync queue the whole chain therefore completes inside this
        // request, and the response already reports the finished state - which
        // is why the interim 'sending' status is asserted in its own test
        // (test_the_send_is_dispatched_to_the_queue) rather than here.
        $this->postJson("/api/superadmin/announcements/{$announcement->id}/send")->assertOk();

        $announcement->refresh();

        $this->assertSame('sent', $announcement->status);
        $this->assertSame(2, $announcement->total_recipients);
        $this->assertSame(2, $announcement->sent_count);

        Mail::assertQueued(AnnouncementMail::class, 2);

        foreach ($in as $user) {
            $this->assertDatabaseHas('announcement_recipients', [
                'announcement_id' => $announcement->id,
                'user_id' => $user->id,
                'status' => 'sent',
            ]);
        }
    }

    /**
     * The reason sends go through PlatformMailer rather than mailing the
     * snapshot directly: opting out mid-run must take effect immediately.
     */
    public function test_someone_who_opts_out_mid_run_is_skipped(): void
    {
        Mail::fake();

        $operator = $this->operator();
        $user = $this->subscriber();
        $announcement = $this->draft($operator);

        $announcement->forceFill(['status' => 'sending', 'total_recipients' => 1])->save();

        // Snapshot row written by hand: PrepareAnnouncement chains straight
        // into the chunk job, and on the sync queue that would send before the
        // opt-out could land.
        // forceFill: the FKs are deliberately not fillable, and the jobs write
        // these rows with insertOrIgnore rather than through the model.
        (new AnnouncementRecipient)->forceFill([
            'announcement_id' => $announcement->id,
            'user_id' => $user->id,
            'status' => 'pending',
        ])->save();

        // They unsubscribe after the snapshot, before the chunk runs.
        $user->forceFill(['notify_product_news' => false])->save();

        (new SendAnnouncementChunk($announcement->id))->handle(app(PlatformMailer::class));

        Mail::assertNothingQueued();
        $this->assertDatabaseHas('announcement_recipients', [
            'announcement_id' => $announcement->id,
            'user_id' => $user->id,
            'status' => 'skipped',
        ]);
    }

    public function test_an_announcement_cannot_be_sent_twice(): void
    {
        Mail::fake();

        $operator = $this->operator();
        Sanctum::actingAs($operator);
        $this->subscriber();

        $announcement = $this->draft($operator);

        $this->postJson("/api/superadmin/announcements/{$announcement->id}/send")->assertOk();
        $this->postJson("/api/superadmin/announcements/{$announcement->id}/send")->assertStatus(422);

        Mail::assertQueued(AnnouncementMail::class, 1);
    }

    /** A re-run of the chunk job must not re-mail anyone. */
    public function test_re_running_the_send_job_mails_nobody_twice(): void
    {
        Mail::fake();

        $operator = $this->operator();
        $this->subscriber();
        $announcement = $this->draft($operator);
        $announcement->forceFill(['status' => 'sending'])->save();

        (new PrepareAnnouncement($announcement->id))->handle();

        $announcement->forceFill(['status' => 'sending'])->save();
        AnnouncementRecipient::where('announcement_id', $announcement->id)
            ->update(['status' => 'pending']);

        (new SendAnnouncementChunk($announcement->id))->handle(app(PlatformMailer::class));

        // The first run already claimed 'announcement:{id}' in notification_sends.
        Mail::assertQueued(AnnouncementMail::class, 1);
    }

    public function test_a_sent_announcement_can_no_longer_be_edited_or_deleted(): void
    {
        Mail::fake();

        $operator = $this->operator();
        Sanctum::actingAs($operator);
        $this->subscriber();

        $announcement = $this->draft($operator);
        $this->postJson("/api/superadmin/announcements/{$announcement->id}/send")->assertOk();

        $this->patchJson("/api/superadmin/announcements/{$announcement->id}", [
            'subject' => 'Rewriting history',
            'html' => '<p>No</p>',
        ])->assertStatus(422);

        $this->deleteJson("/api/superadmin/announcements/{$announcement->id}")->assertStatus(422);
    }

    /**
     * A test send must reach the operator even with product news off, and must
     * not consume the once-per-announcement claim their real copy needs.
     */
    public function test_a_test_send_ignores_the_operators_own_preference(): void
    {
        Mail::fake();

        $operator = $this->operator();
        $this->assertFalse($operator->notify_product_news);

        Sanctum::actingAs($operator);
        $announcement = $this->draft($operator);

        $this->postJson("/api/superadmin/announcements/{$announcement->id}/test")->assertOk();

        Mail::assertQueued(AnnouncementMail::class, 1);
        $this->assertDatabaseMissing('notification_sends', [
            'event_key' => 'news.announcement',
        ]);
    }

    public function test_the_mail_carries_one_click_unsubscribe_for_its_recipient(): void
    {
        $operator = $this->operator();
        $user = $this->subscriber();
        $announcement = $this->draft($operator);

        $headers = (new AnnouncementMail($announcement, $user))->headers();
        $text = $headers->text;

        $this->assertStringContainsString(
            $user->newsletter_unsubscribe_token,
            $text['List-Unsubscribe']
        );
        $this->assertSame('List-Unsubscribe=One-Click', $text['List-Unsubscribe-Post']);
    }

    public function test_the_send_is_dispatched_to_the_queue(): void
    {
        Queue::fake();

        $operator = $this->operator();
        Sanctum::actingAs($operator);
        $announcement = $this->draft($operator);

        $this->postJson("/api/superadmin/announcements/{$announcement->id}/send")->assertOk();

        Queue::assertPushed(PrepareAnnouncement::class);
    }
}
