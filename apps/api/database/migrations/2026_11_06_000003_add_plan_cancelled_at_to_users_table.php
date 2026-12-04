<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer cancelled. The plan keeps working as normal until its expiry
 * date and ends exactly then - no grace, no renewal reminders, no credits
 * auto-renew - which also ends the price lock (App\Support\PlanCancellation).
 * Cleared by a resume, by any paid activation, and by the downgrade itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('plan_cancelled_at')->nullable();
            $table->timestamp('marketing_plan_cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['plan_cancelled_at', 'marketing_plan_cancelled_at']);
        });
    }
};
