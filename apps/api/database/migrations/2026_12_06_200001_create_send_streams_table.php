<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk traffic through the transactional doors (API, MCP, SMTP, automations):
 * one row per detected blast. See App\Services\BulkGate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('send_streams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // sha1 of the normalised subject; null = the whole account.
            $table->string('fingerprint', 40)->nullable();
            $table->string('subject_sample', 200)->nullable();
            // watch | staged | passed | held | released | cancelled | ended
            $table->string('status', 20);
            $table->unsignedTinyInteger('stage')->default(0);
            $table->timestamp('stage_completed_at')->nullable();
            $table->unsignedInteger('sent')->default(0);
            $table->string('reason')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('send_streams');
    }
};
