<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            // Custom key => value map ({{key}} in a broadcast, segment rules).
            // Keys are validated to [a-z0-9_]{1,40} BEFORE they are ever put
            // in a JSON path (SegmentQuery) - never loosen that pattern.
            $table->json('properties')->nullable()->after('last_name');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('properties');
        });
    }
};
