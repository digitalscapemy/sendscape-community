<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where an account last signed in from, for the superadmin user list.
     * security_events already records every auth.login with its IP, but it is
     * pruned at 180 days and a per-row lookup there is a subselect per page;
     * a stamp on the users row survives the prune and costs nothing to read.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('last_login_ip', 45)->nullable()->after('signup_ip'); // 45 = IPv6
            $table->timestamp('last_login_at')->nullable()->after('last_login_ip');
        });

        // Backfill from the ledger: the latest auth.login per user still on file.
        $latest = DB::table('security_events')
            ->where('event', 'auth.login')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->selectRaw('MAX(id) as id');

        DB::table('security_events')
            ->whereIn('id', $latest)
            ->orderBy('id')
            ->select(['id', 'user_id', 'ip_address', 'created_at'])
            ->chunk(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('users')->where('id', $row->user_id)->update([
                        'last_login_ip' => $row->ip_address,
                        'last_login_at' => $row->created_at,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['last_login_ip', 'last_login_at']);
        });
    }
};
