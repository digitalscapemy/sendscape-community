<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Splits the domain blocklist into two independent lists:
 *  - kind=email   : refuses SIGNUP addresses under the domain (ali@x.com);
 *  - kind=sending : refuses the domain as a SENDING domain.
 *
 * Until now one row did both. Every existing row becomes `sending` and gets
 * an `email` twin, so nothing that was refused before is accepted after the
 * deploy - the operator can then lift whichever half they did not mean.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blocked_domains', function (Blueprint $table) {
            $table->string('kind', 16)->default('sending')->after('id');
        });

        Schema::table('blocked_domains', function (Blueprint $table) {
            $table->dropUnique(['domain']);
            $table->unique(['kind', 'domain']);
        });

        $now = now();

        DB::table('blocked_domains')->where('kind', 'sending')->orderBy('id')->each(function ($row) use ($now) {
            DB::table('blocked_domains')->insert([
                'kind' => 'email',
                'domain' => $row->domain,
                'reason' => $row->reason,
                'blocked_by' => $row->blocked_by,
                'created_at' => $row->created_at ?? $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        DB::table('blocked_domains')->where('kind', 'email')->delete();

        Schema::table('blocked_domains', function (Blueprint $table) {
            $table->dropUnique(['kind', 'domain']);
            $table->unique(['domain']);
        });

        Schema::table('blocked_domains', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
