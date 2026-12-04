<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A lower daily cap an operator can set when approving an appeal, for a
 * fixed number of days. Kept off daily_limit itself: PlanActivator and the
 * superadmin plan PATCH recompute that column from the plan map and would
 * silently wipe it. User::effectiveDailyLimit() applies it as a ceiling.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('probation_daily_limit')->nullable();
            $table->timestamp('probation_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['probation_daily_limit', 'probation_until']);
        });
    }
};
