<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where each step sits on the editor canvas: {stepKey: {x, y}}. Kept on the
 * automation, NOT in the versioned graph - dragging a node is not a change
 * to what the automation does, so it must never mint a new version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automations', function (Blueprint $table) {
            $table->json('layout')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('automations', function (Blueprint $table) {
            $table->dropColumn('layout');
        });
    }
};
