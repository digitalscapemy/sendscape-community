<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A DCR client id is public, so it must not identify a connection on its
 * own: two people approving the same client would overwrite each other, and
 * disconnecting one would revoke the other's tokens. A connection is the
 * (client, person) pair.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_connections', function (Blueprint $table) {
            $table->dropUnique(['oauth_client_id']);
            $table->unique(['oauth_client_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('mcp_connections', function (Blueprint $table) {
            $table->dropUnique(['oauth_client_id', 'user_id']);
            $table->unique('oauth_client_id');
        });
    }
};
