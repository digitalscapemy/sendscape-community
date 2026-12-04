<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotency-Key store for POST /v1/emails (and the batch endpoint).
 *
 * A dedicated table, not the cache: the cache is flushable and evictable,
 * and the claim IS the unique index - insertOrIgnore either wins the row or
 * finds the earlier request, with no read-then-write race (see
 * App\Models\IdempotencyKey::claim). Scoped per API key: two keys on one
 * account are independent namespaces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained()->cascadeOnDelete();
            $table->string('key_hash', 64);          // sha256 of the customer's Idempotency-Key
            $table->string('request_hash', 64);      // sha256 of the canonical JSON body
            $table->string('status', 16)->default('in_progress'); // in_progress|completed
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->foreignId('send_log_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['api_key_id', 'key_hash']);
            $table->index('expires_at'); // logs:prune
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
