<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per SES event we handle for a message (delivered, delayed, bounced,
 * complained, rejected, opened, clicked): the timeline behind the send-log
 * drawer. Written with insertOrIgnore against (send_log_id, dedupe), which is
 * what makes SNS at-least-once redelivery - and the identity-notification /
 * configuration-set duplicate of the same Delivery - a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('send_log_events', function (Blueprint $table) {
            $table->id();
            // No FK on purpose: SQLite's INSERT OR IGNORE silently drops rows
            // that violate one, and a pruned log must not cascade away its
            // timeline before logs:prune gets to it (same as webhook_deliveries).
            $table->unsignedBigInteger('send_log_id')->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('recipient')->nullable();
            $table->json('payload')->nullable();
            // sha1 of the natural key (type + recipient / timestamp / ip / link);
            // a hash column so the unique index is never NULL-lenient on Postgres.
            $table->string('dedupe', 40);
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['send_log_id', 'dedupe']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('send_log_events');
    }
};
