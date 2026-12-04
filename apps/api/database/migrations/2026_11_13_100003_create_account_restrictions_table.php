<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per pause or suspension, opened and closed by RestrictionObserver
 * whenever users.is_paused / users.suspended_at change - so every rail
 * (reputation, abuse, SES tenant, operator) lands here without each one
 * having to remember to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_restrictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 16); // pause | suspend
            $table->string('source', 32)->nullable();
            $table->string('reason')->nullable();
            $table->json('details')->nullable();
            $table->json('health_snapshot')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('lift_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type', 'lifted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_restrictions');
    }
};
