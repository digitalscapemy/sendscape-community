<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer-facing outbound webhooks: an HTTPS URL that receives signed
 * email.* / suppression.* events. The signing secret must be READABLE (we
 * sign every delivery with it), so it is an encrypted cast like
 * settings.value - not a hash like api_keys.hash - with the same show-once
 * UX as a key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->text('secret');
            $table->json('events');
            $table->string('description')->nullable();
            $table->boolean('enabled')->default(true);
            // Consecutive final failures; reset on any success. At the
            // threshold the endpoint is disabled and the owner mailed.
            $table->unsignedInteger('failure_streak')->default(0);
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_endpoints');
    }
};
