<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A per-row ownership token (App\Support\DomainOwnership). The SES identity -
 * and so its DKIM records - is shared by every account that adds a domain,
 * so DKIM alone cannot tell the real owner from a squatter who added the
 * same name first. When two accounts hold the same pending domain, a row
 * verifies only once `_sendscape.<domain>` TXT carries ITS token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->string('ownership_token', 40)->nullable();
        });

        DB::table('domains')->whereNull('ownership_token')->orderBy('id')->select('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('domains')->where('id', $row->id)->update(['ownership_token' => bin2hex(random_bytes(16))]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('ownership_token');
        });
    }
};
