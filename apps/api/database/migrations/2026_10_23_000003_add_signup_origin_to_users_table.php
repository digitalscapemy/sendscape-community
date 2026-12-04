<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a signup came from, for superadmin > Analytics: the country of the
 * signup request, and the same day-scoped visitor hash page_views uses, which
 * links an account to the pages and referrer that brought it in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('signup_country', 2)->nullable()->after('signup_ip');
            $table->string('signup_visitor', 32)->nullable()->after('signup_country');
            $table->index('signup_country');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['signup_country']);
            $table->dropColumn(['signup_country', 'signup_visitor']);
        });
    }
};
