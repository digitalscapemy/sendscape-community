<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * (contact_id, automation_id, status): the re-entry guard in
 * AutomationEngine::mayEnrol() asks on every triggering event whether this
 * contact already has an active run of this automation. (automation_id,
 * status) alone would scan every active run of a large automation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_runs', function (Blueprint $table) {
            $table->index(['contact_id', 'automation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('automation_runs', function (Blueprint $table) {
            $table->dropIndex(['contact_id', 'automation_id', 'status']);
        });
    }
};
