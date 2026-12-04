<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The marketing product's own plan dimension, held alongside the
            // transactional `plan`. Defaults mirrored in User::$attributes.
            $table->string('marketing_plan')->default('free');
            $table->timestamp('marketing_plan_expires_at')->nullable();
            $table->timestamp('marketing_last_renewal_reminder_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['marketing_plan', 'marketing_plan_expires_at', 'marketing_last_renewal_reminder_at']);
        });
    }
};
