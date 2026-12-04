<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Opt-IN (default off): when the monthly transactional limit is
            // hit, auto-purchase 1,000-email blocks from prepaid credits
            // instead of rejecting. Deliberately off by default - keeps the
            // "no surprise charges" promise truthful.
            $table->boolean('allow_email_overage')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('allow_email_overage');
        });
    }
};
