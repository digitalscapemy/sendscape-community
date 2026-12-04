<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The day-of-month of this timestamp anchors the user's monthly quota
     * period. Null falls back to created_at (signup anniversary); the CHIP
     * billing flow will set it to the subscription start date.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('billing_anchor_at')->nullable()->after('monthly_limit');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('billing_anchor_at');
        });
    }
};
