<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator-set economics and SES quota per sending region (superadmin >
 * Regions): what 1,000 emails cost us there, and the region's SES send rate
 * and 24-hour quota that App\Services\RegionThrottle paces every send to.
 * Null limits = not enforced. Platform data, not user-owned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ses_region_settings', function (Blueprint $table) {
            $table->id();
            $table->string('region', 32)->unique();
            $table->decimal('cost_per_1000_usd', 10, 4)->nullable();
            $table->unsignedInteger('max_send_rate')->nullable();
            $table->unsignedInteger('max_24h_send')->nullable();
            // Share of both limits bulk traffic (broadcasts, automations)
            // must leave free, so transactional mail always has room.
            $table->unsignedTinyInteger('transactional_reserve_percent')->default(10);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ses_region_settings');
    }
};
