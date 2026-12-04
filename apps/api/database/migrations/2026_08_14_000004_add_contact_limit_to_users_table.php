<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Marketing-product cap: how many contacts this account may store.
            // Derived from the marketing plan map on plan changes; default is
            // the free tier. Mirrored in User::$attributes (SQLite rebuilds
            // tables on ALTER and has dropped column defaults before).
            $table->unsignedInteger('contact_limit')->default(1000);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('contact_limit');
        });
    }
};
