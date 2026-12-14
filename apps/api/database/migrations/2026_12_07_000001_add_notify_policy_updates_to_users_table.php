<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Policy-update emails become opt-out (default ON). An account that turns
 * them off is told about changes by the dashboard notice instead, which must
 * be acknowledged - see PolicyNotices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('notify_policy_updates')->default(true)->after('notify_product_news');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notify_policy_updates');
        });
    }
};
