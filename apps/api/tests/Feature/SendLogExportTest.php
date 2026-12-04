<?php

namespace Tests\Feature;

use App\Http\Controllers\SendLogController;
use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SendLogExportTest extends TestCase
{
    use RefreshDatabase;

    protected function rows(string $csv): array
    {
        return array_values(array_filter(array_map('str_getcsv', explode("\n", trim($csv)))));
    }

    public function test_the_export_is_the_filtered_list_newest_first_with_flattened_columns(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        SendLog::create(['user_id' => $user->id, 'from_address' => 'hi@example.com', 'to_address' => 'a@dest.com', 'subject' => 'first', 'status' => 'delivered',
            'recipients' => ['to' => ['a@dest.com'], 'cc' => ['c@dest.com'], 'bcc' => []], 'tags' => ['category' => 'welcome']]);
        SendLog::create(['user_id' => $user->id, 'from_address' => 'hi@example.com', 'to_address' => 'b@dest.com', 'subject' => '=HYPERLINK("x")', 'status' => 'accepted']);
        SendLog::create(['user_id' => User::factory()->create()->id, 'from_address' => 'x@y.com', 'to_address' => 'z@dest.com', 'subject' => 'theirs', 'status' => 'accepted']);

        $response = $this->get('/api/send-logs/export.csv')->assertOk();
        $this->assertStringContainsString('send-logs-', $response->headers->get('content-disposition'));
        $rows = $this->rows($response->streamedContent());

        $this->assertSame(['id', 'message_id', 'status', 'from', 'to', 'cc', 'bcc', 'reply_to', 'subject', 'tags', 'channel', 'error', 'created_at', 'last_event_at', 'bounce_type', 'opened_at', 'clicked_at', 'open_count', 'click_count'], $rows[0]);
        $this->assertCount(3, $rows, 'header + own two rows, never someone else\'s');
        $this->assertSame("'=HYPERLINK(\"x\")", $rows[1][8], 'formula cells are neutralised');
        $this->assertSame('first', $rows[2][8]);
        $this->assertSame('c@dest.com', $rows[2][5]);
        $this->assertSame('category=welcome', $rows[2][9]);

        $filtered = $this->rows($this->get('/api/send-logs/export.csv?status=delivered')->assertOk()->streamedContent());
        $this->assertCount(2, $filtered);
        $this->assertSame('delivered', $filtered[1][2]);
    }

    public function test_csv_safe_only_touches_dangerous_leading_characters(): void
    {
        $this->assertSame("'+60123", SendLogController::csvSafe('+60123'));
        $this->assertSame("'-1", SendLogController::csvSafe('-1'));
        $this->assertSame("'@here", SendLogController::csvSafe('@here'));
        $this->assertSame('plain', SendLogController::csvSafe('plain'));
        $this->assertSame(42, SendLogController::csvSafe(42));
        $this->assertNull(SendLogController::csvSafe(null));
    }
}
