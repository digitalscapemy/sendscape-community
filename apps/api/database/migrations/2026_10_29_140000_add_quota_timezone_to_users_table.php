<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The zone a user's DAILY quota resets in (midnight there), locked once set:
 * captured from the browser at signup, or chosen once in the dashboard's
 * required "quota timezone" popup by accounts that predate it. Only an
 * operator can change it afterwards - a free-to-edit zone would hand out an
 * extra day of quota every time someone hopped zones.
 *
 * Null = not chosen yet; the daily key falls back to config('app.timezone')
 * (Asia/Kuala_Lumpur), exactly as before. Separate from users.timezone,
 * which stays display-only and editable. The monthly period is unchanged
 * (billing anniversary, app timezone).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('quota_timezone', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('quota_timezone');
        });
    }
};
