<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            // SES bounceType (Permanent | Transient | Undetermined). Null on
            // rows from before 2026-09-07 and on non-bounced rows. Transient
            // (soft) bounces are excluded from the reputation bounce rate,
            // matching what AWS measures - see SendLog::scopeHardBounced.
            $table->string('bounce_type', 16)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->dropColumn('bounce_type');
        });
    }
};
