<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            // Lowercase SES MailFromDomainStatus: pending|success|failed|temporary_failure.
            // Defaults to pending so existing rows are picked up by domains:poll,
            // which registers the custom MAIL FROM with SES (lazy backfill).
            $table->string('mail_from_status')->default('pending')->after('dkim_status');
        });

        // Rows created before this feature stored "mail.<domain>" (the old config
        // default) but the value was never registered with SES nor shown to
        // customers, so it is safe to recompute under the new "send." default.
        // String concat via || works on both SQLite (dev) and Postgres (prod).
        DB::table('domains')->update(['mail_from_domain' => DB::raw("'send.' || domain")]);
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('mail_from_status');
        });
    }
};
