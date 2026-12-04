<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API key scopes: full_access (default - every existing key) or
 * sending_access (POST /v1/emails only), optionally bound to one sending
 * domain. domains soft-delete, so nullOnDelete never fires from the
 * dashboard: a key bound to a deleted domain becomes dead, never wider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->string('permission', 32)->default('full_access')->after('name');
            $table->foreignId('domain_id')->nullable()->after('permission')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('domain_id');
            $table->dropColumn('permission');
        });
    }
};
