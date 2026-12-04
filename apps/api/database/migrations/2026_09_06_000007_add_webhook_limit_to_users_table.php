<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Mirrors seat_limit exactly: operator-controlled, never fillable, derived from the plan map. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('webhook_limit')->default(1)->after('seat_limit');
        });

        // Existing users take their current plan's allowance. Literal values
        // as of 2026-09-06: the plan map has since moved from config into the
        // plans table (2026_10_22_100001), which does not exist yet here.
        foreach (['free' => 1, 'starter' => 3, 'growth' => 10] as $plan => $limit) {
            DB::table('users')->where('plan', $plan)->update(['webhook_limit' => $limit]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('webhook_limit');
        });
    }
};
