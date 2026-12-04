<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SendLogPresenterTest extends TestCase
{
    use RefreshDatabase;

    protected function log(User $user, array $attrs = []): SendLog
    {
        return SendLog::create(array_merge([
            'user_id' => $user->id,
            'from_address' => 'hi@example.com',
            'to_address' => 'a@dest.com',
            'subject' => 'Hi',
            'status' => 'accepted',
        ], $attrs));
    }

    public function test_the_public_shape_has_exactly_these_keys_and_no_tenancy_fields(): void
    {
        $user = User::factory()->create();
        $log = $this->log($user, [
            'ses_message_id' => 'ses-1',
            'recipients' => ['to' => ['a@dest.com'], 'cc' => ['c@dest.com'], 'bcc' => []],
            'reply_to' => ['r@example.com'],
            'tags' => ['category' => 'welcome'],
            'attachments' => [['filename' => 'a.pdf', 'content_type' => 'application/pdf', 'size' => 10]],
        ]);

        $public = $log->fresh()->presentPublic();

        $this->assertSame(
            ['id', 'message_id', 'from', 'to', 'cc', 'bcc', 'reply_to', 'subject', 'tags', 'status', 'error', 'channel', 'created_at', 'last_event_at', 'bounce_type', 'opened_at', 'clicked_at', 'open_count', 'click_count'],
            array_keys($public),
        );
        $this->assertSame('ses-1', $public['message_id']);
        $this->assertSame(['c@dest.com'], $public['cc']);
        $this->assertSame([['name' => 'category', 'value' => 'welcome']], $public['tags']);
        $this->assertArrayNotHasKey('user_id', $public);
        $this->assertArrayNotHasKey('attachments', $public);
    }

    public function test_legacy_rows_without_recipients_fall_back_to_the_to_address(): void
    {
        $log = $this->log(User::factory()->create());

        $public = $log->fresh()->presentPublic();

        $this->assertSame(['a@dest.com'], $public['to']);
        $this->assertSame([], $public['cc']);
        $this->assertSame([], $public['tags']);
        $this->assertSame($public['created_at'], $public['last_event_at']);
    }

    public function test_last_event_at_moves_with_a_status_update(): void
    {
        $log = $this->log(User::factory()->create());
        $before = $log->fresh()->presentPublic()['last_event_at'];

        $this->travel(5)->seconds();
        $log->update(['status' => 'delivered']);

        $after = $log->fresh()->presentPublic();
        $this->assertSame('delivered', $after['status']);
        $this->assertNotSame($before, $after['last_event_at']);
    }

    public function test_with_tag_filters_by_name_or_name_and_value(): void
    {
        $user = User::factory()->create();
        $this->log($user, ['tags' => ['category' => 'welcome']]);
        $this->log($user, ['tags' => ['category' => 'receipt', 'order' => '42']]);
        $this->log($user, ['tags' => null]);

        $this->assertSame(1, $user->sendLogs()->withTag('category', 'welcome')->count());
        $this->assertSame(2, $user->sendLogs()->withTag('category')->count());
        $this->assertSame(1, $user->sendLogs()->withTag('order', '42')->count());
        $this->assertSame(0, $user->sendLogs()->withTag('category', 'nope')->count());
        $this->assertSame(0, $user->sendLogs()->withTag('missing')->count());
    }

    public function test_not_sandbox_excludes_sandbox_rows(): void
    {
        $user = User::factory()->create();
        $this->log($user, ['channel' => 'sandbox']);
        $this->log($user, ['channel' => 'api']);

        $this->assertSame(1, $user->sendLogs()->notSandbox()->count());
    }
}
