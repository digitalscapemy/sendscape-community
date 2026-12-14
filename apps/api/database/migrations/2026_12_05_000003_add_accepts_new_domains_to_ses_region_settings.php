<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Superadmin > Regions switch: whether a region takes NEW domains.
 * Null = follow SES_REGIONS_ENABLED (env); true/false = the operator's
 * choice, which wins. Domains already in a region keep sending there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ses_region_settings', function (Blueprint $table) {
            $table->boolean('accepts_new_domains')->nullable()->after('transactional_reserve_percent');
        });
    }

    public function down(): void
    {
        Schema::table('ses_region_settings', function (Blueprint $table) {
            $table->dropColumn('accepts_new_domains');
        });
    }
};
