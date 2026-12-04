<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof that an account agreed to the sending rules - which policy, which
 * version, who clicked, from where, and in what context (signup, adding a
 * domain, the MCP tool, an operator acting for them).
 *
 * Append-only: nothing in the app updates or deletes a row. user_id is
 * nullOnDelete and the email is kept as a hash, so the record outlives a hard
 * account delete as evidence in a later dispute (Terms, "Records we keep").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email_hash', 64)->nullable();
            $table->string('policy', 32);
            $table->string('version', 32);
            $table->string('context', 32);
            $table->string('domain')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_acceptances');
    }
};
