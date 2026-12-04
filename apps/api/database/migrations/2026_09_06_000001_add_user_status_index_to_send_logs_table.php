<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SuppressionService::evaluateReputation counts a user's rows by status on
 * every bounce/complaint webhook. Without this index each count walks the
 * user's whole history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'status']);
        });
    }
};
