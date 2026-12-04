<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator suspension - a full lockout, distinct from `is_paused`.
 *
 * Pause is the SENDING kill switch (the reputation rail, also tripped
 * automatically by SuppressionService). Suspension is an operator decision
 * about the whole account: no sign-in, no dashboard, no API key, no SMTP.
 * Kept as its own pair of columns so lifting one never lifts the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('paused_reason');
            $table->string('suspended_reason', 255)->nullable()->after('suspended_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['suspended_at', 'suspended_reason']);
        });
    }
};
