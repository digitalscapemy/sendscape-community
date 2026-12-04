<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks accounts whose limits an operator set by hand. A plan edit in
 * superadmin propagates the new limits to everyone on that plan EXCEPT these
 * rows; activation, downgrade and "reset to plan defaults" clear the flag.
 * Defaults restated in User::$attributes (SQLite drops defaults on ALTER).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('limits_overridden')->default(false);
            $table->boolean('marketing_limits_overridden')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['limits_overridden', 'marketing_limits_overridden']);
        });
    }
};
