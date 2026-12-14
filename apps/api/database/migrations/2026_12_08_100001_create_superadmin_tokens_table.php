<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Superadmin API tokens (`sa_...`) for the operator CLI / local admin MCP.
     * Only the SHA-256 of the token is stored. Read-only in phase 1: the
     * middleware refuses anything but GET on the superadmin routes.
     */
    public function up(): void
    {
        Schema::create('superadmin_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('token_hash', 64)->unique();
            $table->string('prefix', 12);
            $table->json('scopes');
            $table->json('allowed_ips')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('superadmin_tokens');
    }
};
