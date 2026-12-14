<?php

use App\Models\SendLog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why a message is still in transit, for the Reason column of the send
     * logs: the latest SES delay ("Recipient inbox full (4.2.2)") or, once
     * sends:close-stale has run, that no final result came within 48 hours.
     * Backfilled from the delayed events already recorded.
     */
    public function up(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->string('status_reason', 255)->nullable();
        });

        DB::table('send_logs')->where('status', 'delayed')->orderBy('id')->select('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $payload = DB::table('send_log_events')
                        ->where('send_log_id', $row->id)->where('type', 'delayed')
                        ->orderByDesc('occurred_at')->orderByDesc('id')->value('payload');
                    $detail = is_string($payload) ? (json_decode($payload, true) ?: []) : [];
                    DB::table('send_logs')->where('id', $row->id)->update([
                        'status_reason' => SendLog::delayReason($detail['type'] ?? null, $detail['recipients'][0]['status'] ?? null),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->dropColumn('status_reason');
        });
    }
};
