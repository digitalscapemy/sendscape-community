<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per AI-assistant connector install (claude.ai, ChatGPT, Cursor...).
 *
 * Dynamic Client Registration mints a fresh OAuth client for every install,
 * so the client id IS the connection. The row pins which ACCOUNT that install
 * acts on - a person may belong to several, and a Passport token only knows
 * the person. Chosen on the consent screen; re-checked on every /mcp request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('oauth_client_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('client_name')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('account_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_connections');
    }
};
