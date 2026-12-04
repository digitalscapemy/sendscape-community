<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            // SES bounceSubType (General, NoEmail, MailboxFull, OnAccountSuppressionList, ...).
            // The suppression-list sub types do not count toward AWS's bounce
            // rate, so SendLog::scopeHardBounced excludes them too.
            $table->string('bounce_sub_type', 40)->nullable()->after('bounce_type');
            // Engagement from the configuration set's Open/Click events. Counts
            // are gated on the send_log_events insert, so SNS redeliveries never
            // double-count. Defaults restated in SendLog::$attributes (SQLite
            // rebuilds the table on ALTER and drops them).
            $table->timestamp('opened_at')->nullable()->after('error');
            $table->timestamp('clicked_at')->nullable()->after('opened_at');
            $table->unsignedInteger('open_count')->default(0)->after('clicked_at');
            $table->unsignedInteger('click_count')->default(0)->after('open_count');
            // The delivery-health scan is platform-wide by time window; every
            // other index on this table leads with user_id.
            $table->index(['created_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'status']);
            $table->dropColumn(['bounce_sub_type', 'opened_at', 'clicked_at', 'open_count', 'click_count']);
        });
    }
};
