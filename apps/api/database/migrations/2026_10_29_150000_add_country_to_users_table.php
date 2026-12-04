<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The account's country (ISO 3166-1 alpha-2), confirmed by the customer
 * together with the quota timezone: the dashboard popup asks for the country
 * first and the timezone follows from it. Locked with quota_timezone (same
 * write path, App\Support\QuotaTimezone). At signup it is derived from the
 * browser's zone. Not signup_country - that one is the signup IP's country,
 * kept for analytics.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('country', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('country');
        });
    }
};
