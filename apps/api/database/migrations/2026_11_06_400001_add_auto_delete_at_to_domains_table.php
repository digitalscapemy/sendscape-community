<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deadline for an unverified domain (config/domains.php). NULL = never
 * auto-removed: verified domains, and domains that verified once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('auto_delete_at')->nullable()->after('last_checked_at');
            $table->index('auto_delete_at');
        });

        $ttl = (int) config('domains.unverified_ttl_days', 14);

        if ($ttl <= 0) {
            return;
        }

        // Existing unverified rows get a FULL fresh window from deploy (and the
        // warning mail before it ends), never a deadline already in the past.
        // A row that has sent mail was verified at some point - its DNS broke
        // later - so it is left alone, exactly like one that is verified now.
        // Checked per row on the (user_id, domain_id, created_at) index: the
        // pending set is small, send_logs is not.
        $deadline = now()->addDays($ttl);

        DB::table('domains')
            ->whereNull('deleted_at')
            ->where('verification_status', '!=', 'verified')
            ->whereNull('verified_at')
            ->orderBy('id')
            ->select(['id', 'user_id'])
            ->chunk(500, function ($rows) use ($deadline) {
                foreach ($rows as $row) {
                    $hasSent = DB::table('send_logs')
                        ->where('user_id', $row->user_id)
                        ->where('domain_id', $row->id)
                        ->exists();

                    if (! $hasSent) {
                        DB::table('domains')->where('id', $row->id)->update(['auto_delete_at' => $deadline]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropIndex(['auto_delete_at']);
            $table->dropColumn('auto_delete_at');
        });
    }
};
