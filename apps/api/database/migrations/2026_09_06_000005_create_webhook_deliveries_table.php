<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per (endpoint, event): the payload as sent, the attempt count and
 * the last response. Append-only apart from the delivery job's own updates;
 * pruned after 30 days by logs:prune. unique(endpoint_id, event_id) is the
 * dedupe for at-least-once sources (SNS) and is written with insertOrIgnore.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
            $table->string('event', 64);
            $table->string('event_id', 40);
            // A plain reference, no FK: the log may be pruned (logs:prune) before
            // the delivery is, and an FK would turn that into a lost event.
            $table->unsignedBigInteger('send_log_id')->nullable()->index();
            $table->json('payload');
            $table->unsignedTinyInteger('attempts')->default(0);
            // pending | delivered | failed - string, not a DB enum (portable).
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->unsignedInteger('response_ms')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['endpoint_id', 'event_id']);
            $table->index(['endpoint_id', 'created_at']);
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
    }
};
