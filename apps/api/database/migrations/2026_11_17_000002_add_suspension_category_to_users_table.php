<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A suspension's category (App\Support\SuspensionCategories) and its
 * operator-only evidence, mirroring paused_source / paused_details. Existing
 * suspensions keep NULL = "not recorded" (treated as abuse where it matters).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('suspended_source', 32)->nullable()->after('suspended_reason');
            $table->json('suspended_details')->nullable()->after('suspended_source');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['suspended_source', 'suspended_details']);
        });
    }
};
