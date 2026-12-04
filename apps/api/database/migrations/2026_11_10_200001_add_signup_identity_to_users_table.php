<?php

use App\Services\EmailBans;
use App\Support\EmailDomain;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One person, one email + the per-domain signup hold.
 *
 * email_canonical is unique but NULLABLE on purpose. Production may already
 * hold accounts that normalise to one address (a+1@gmail.com, a@gmail.com).
 * The backfill gives the canonical value to the OLDEST of each set and leaves
 * the rest NULL, so the unique index can never fail on existing data and those
 * accounts keep working untouched. Both SQLite and Postgres allow many NULLs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email_canonical')->nullable();
            $table->string('email_domain')->nullable();
            $table->timestamp('held_at')->nullable();
            $table->string('held_reason')->nullable();
            $table->unique('email_canonical');
            $table->index(['email_domain', 'created_at']);
        });

        $seen = [];
        $duplicates = 0;

        DB::table('users')->select('id', 'email')->orderBy('id')->chunkById(500, function ($rows) use (&$seen, &$duplicates) {
            foreach ($rows as $row) {
                $canonical = EmailBans::normalize((string) $row->email);
                $isFirst = ! isset($seen[$canonical]);
                $seen[$canonical] = true;
                $duplicates += $isFirst ? 0 : 1;

                DB::table('users')->where('id', $row->id)->update([
                    'email_canonical' => $isFirst ? $canonical : null,
                    'email_domain' => EmailDomain::registrable((string) $row->email),
                ]);
            }
        });

        if ($duplicates > 0) {
            Log::warning("Canonical email backfill: {$duplicates} existing account(s) share an inbox with an older account and were left as they are.");
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['email_canonical']);
            $table->dropIndex(['email_domain', 'created_at']);
            $table->dropColumn(['email_canonical', 'email_domain', 'held_at', 'held_reason']);
        });
    }
};
