<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How a region's broadcasts reach SES: `direct` (this server calls SES,
     * the behaviour until now) or `sqs` (the region's send plane cell).
     * Default direct, so nothing changes until an operator switches a region.
     */
    public function up(): void
    {
        Schema::table('ses_region_settings', function (Blueprint $table) {
            $table->string('send_mode', 16)->default('direct');
        });
    }

    public function down(): void
    {
        Schema::table('ses_region_settings', function (Blueprint $table) {
            $table->dropColumn('send_mode');
        });
    }
};
