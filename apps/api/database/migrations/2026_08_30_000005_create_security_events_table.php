<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only security and account-control ledger.
     *
     * wallet_transactions is the money equivalent; this is the credential and
     * account-control one. Deliberately ONE table for two audiences: the
     * customer's own activity feed and the long-deferred superadmin audit log.
     * Building the customer half now and a second table later would guarantee
     * two schemas that never quite agree, so operator actions are written here
     * from day one and only the operator-facing UI is deferred.
     */
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table) {
            $table->id();

            // The SUBJECT: whose account this happened to. Nullable so a purge
            // can leave a system-scoped tombstone row behind.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();

            // The ACTOR: who did it. Equals user_id for self-service, differs
            // when an operator acts on a customer, null for the scheduler.
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();

            // Denormalised on purpose: a demoted operator's history must still
            // read as an operator action, and is_superadmin is mutable.
            $table->string('actor_type', 20)->default('user'); // user|superadmin|system

            $table->string('event', 64);
            $table->string('ip_address', 45)->nullable();       // 45 = IPv6
            $table->string('user_agent', 255)->nullable();

            // Small, non-secret context only. See SecurityLog's docblock.
            $table->json('meta')->nullable();

            // Append-only, like wallet_transactions: created_at only.
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
    }
};
