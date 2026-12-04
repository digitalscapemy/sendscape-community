<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the identity's SNS notification topics (Bounce/Complaint/Delivery)
     * were successfully registered with SES. Null = not yet configured, which
     * the verify endpoint and domains:sync-notifications use to heal without
     * extra AWS reads.
     */
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('ses_notifications_at')->nullable()->after('mail_from_status');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('ses_notifications_at');
        });
    }
};
