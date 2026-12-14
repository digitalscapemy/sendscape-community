<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staged broadcasts (2026-12-05): a broadcast goes out in waves
 * (config/marketing.php 'staged') and waits for the wave's bounces before the
 * next one. `stage` = waves already cleared; `stage_completed_at` = when the
 * current wave finished sending (the wait starts there); `staged_since` =
 * where the evidence starts after a resume (null = the whole broadcast).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->unsignedTinyInteger('stage')->default(0);
            $table->timestamp('stage_completed_at')->nullable();
            $table->timestamp('staged_since')->nullable();
            $table->unsignedTinyInteger('resume_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn(['stage', 'stage_completed_at', 'staged_since', 'resume_count']);
        });
    }
};
