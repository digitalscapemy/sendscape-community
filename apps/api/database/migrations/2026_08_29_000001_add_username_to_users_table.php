<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Public handle, shown as "@name" and used as the dashboard URL
            // segment (/user/{username}). Stored WITHOUT the @ - the prefix is
            // presentation only, so it never has to be stripped on the way in
            // or doubled on the way out.
            //
            // Nullable on purpose. Registration requires one from here on, but
            // every existing account - and every Google sign-in, which never
            // sees the register form - starts without one and is prompted on
            // next load. Null therefore means "not chosen yet", and the
            // frontend gates the dashboard on it.
            //
            // 30 chars matches the validation cap in App\Support\Username.
            $table->string('username', 30)->nullable()->unique()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Drop the index first: SQLite rebuilds the table on ALTER and
            // leaves the unique index dangling otherwise.
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
