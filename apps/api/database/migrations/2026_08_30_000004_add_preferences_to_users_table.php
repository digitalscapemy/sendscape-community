<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * DISPLAY PREFERENCES ONLY.
     *
     * A user timezone is a rendering concern and may appear in exactly two
     * places: PresentsUser (transport to the frontend) and
     * User::formatForUser() (mail display). It must NEVER reach a query, a
     * period key, a scheduler expression, or a now() comparison.
     *
     * Quota period keys (QuotaCounter::dayKey/monthKey), billing:process at
     * 00:05, StatsController's date(created_at) grouping and the superadmin
     * "today" figures all stay on config('app.timezone') = Asia/Kuala_Lumpur,
     * forever. Shifting any of those per user re-keys every counter and
     * silently resets or double-counts quota. PreferencesApiTest pins this.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('timezone', 64)->default('Asia/Kuala_Lumpur')->after('avatar');
            $table->string('time_format', 2)->default('12')->after('timezone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['timezone', 'time_format']);
        });
    }
};
