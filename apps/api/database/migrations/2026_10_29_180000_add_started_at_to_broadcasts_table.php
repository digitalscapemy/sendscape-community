<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a broadcast actually began sending (send-now click, or the
     * scheduler firing it). With `sent_at` - already the moment it finished -
     * this gives how long each broadcast took.
     */
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->after('scheduled_at');
        });

        // Backfill: PrepareBroadcast snapshots the audience into
        // broadcast_recipients the moment sending starts, so the earliest
        // recipient row is the start to within seconds. Correlated subquery so
        // one statement runs unchanged on SQLite and Postgres.
        DB::statement("
            update broadcasts
            set started_at = (
                select min(r.created_at) from broadcast_recipients r where r.broadcast_id = broadcasts.id
            )
            where started_at is null
              and status in ('sending', 'sent', 'failed')
        ");
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn('started_at');
        });
    }
};
