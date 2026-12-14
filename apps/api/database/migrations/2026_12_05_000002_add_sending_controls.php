<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resend + Mailgun sending controls (2026-12-05):
 *
 *  - Mailgun custom sending limit: the customer's own monthly cap. Reaching
 *    it stops sending (`custom_limit_reached_at`) until the customer
 *    re-enables it for the rest of the period (`custom_limit_reenabled_key`).
 *  - Resend overage cap: pay-as-you-go stops at this % of the monthly quota.
 *  - Mailgun domain disable: one domain stops on its own bounce/complaint
 *    rate instead of the whole account.
 *  - Resend deliverability insights: a small snapshot of the message taken
 *    at send time (bodies are not stored).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('custom_monthly_limit')->nullable();
            $table->timestamp('custom_limit_reached_at')->nullable();
            $table->string('custom_limit_reenabled_key', 20)->nullable();
            $table->unsignedSmallInteger('overage_cap_percent')->default(400);
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('disabled_at')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->json('disabled_details')->nullable();
            $table->timestamp('reenabled_at')->nullable();
        });

        Schema::table('send_logs', function (Blueprint $table) {
            $table->json('insights')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->dropColumn('insights');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn(['disabled_at', 'disabled_reason', 'disabled_details', 'reenabled_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'custom_monthly_limit', 'custom_limit_reached_at',
                'custom_limit_reenabled_key', 'overage_cap_percent',
            ]);
        });
    }
};
