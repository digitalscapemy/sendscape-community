<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WHY an account was paused, for the operator. `paused_reason` stays the
 * customer-facing sentence (it is mailed and shown on their dashboard);
 * these columns carry the operator-only specifics: when, which rail
 * (reputation | abuse | ses_tenant | manual | account_deleted) and the
 * evidence (matched brand/value, scanner reasons + score, bounce/complaint
 * counts, the triggering send log, the operator who paused).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable()->after('paused_reason');
            $table->string('paused_source', 32)->nullable()->after('paused_at');
            $table->json('paused_details')->nullable()->after('paused_source');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['paused_at', 'paused_source', 'paused_details']);
        });
    }
};
