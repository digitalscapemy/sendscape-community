<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Usernames are gone (2026-10-29): the dashboard lives at /admin/* and the
     * acting account is selected by id. Every stored handle goes with the
     * column - there is nothing left that reads it.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'username')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            // Drop the index first: SQLite rebuilds the table on ALTER and
            // leaves the unique index dangling otherwise.
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 30)->nullable()->unique()->after('name');
        });
    }
};
