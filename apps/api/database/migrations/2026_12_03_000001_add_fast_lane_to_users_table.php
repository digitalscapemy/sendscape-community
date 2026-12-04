<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator-only "fast lane": the account's API/SMTP sends are accepted at
 * once and handed to SES by the dedicated `fastlane` queue workers instead of
 * inside the request (SendCore::send). Off for everyone by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('fast_lane')->default(false)->after('brand_exempt');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('fast_lane');
        });
    }
};
