<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * (automation_id, status): active-run counts per automation and, later, the
 * per-automation run stats. (status, updated_at): the stuck-run sweep in
 * automations:wake, which looks for `running` rows that have gone quiet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_runs', function (Blueprint $table) {
            $table->index(['automation_id', 'status']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('automation_runs', function (Blueprint $table) {
            $table->dropIndex(['automation_id', 'status']);
            $table->dropIndex(['status', 'updated_at']);
        });
    }
};
