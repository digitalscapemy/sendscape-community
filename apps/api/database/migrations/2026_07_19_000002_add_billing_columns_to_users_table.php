<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Null = free plan, or a complimentary paid plan that never expires
            // (superadmin-granted). The daily billing command only touches users
            // where this is set.
            $table->timestamp('plan_expires_at')->nullable();
            // Single column serves both the T-3 and expiry-day reminders: the
            // thresholds are strictly ordered, and activation resets it to null.
            $table->timestamp('last_renewal_reminder_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['plan_expires_at', 'last_renewal_reminder_at']);
        });
    }
};
