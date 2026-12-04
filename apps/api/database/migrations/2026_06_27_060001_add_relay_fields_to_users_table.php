<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id')->nullable()->unique()->after('email');
            $table->string('avatar')->nullable()->after('google_id');

            // Plan + quota. Free beta defaults: 100/day, 3,000/month.
            $table->string('plan')->default('free')->after('avatar');
            $table->unsignedInteger('daily_limit')->default(100)->after('plan');
            $table->unsignedInteger('monthly_limit')->default(3000)->after('daily_limit');

            // The instant kill switch.
            $table->boolean('is_paused')->default(false)->after('monthly_limit');
            $table->string('paused_reason')->nullable()->after('is_paused');

            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'google_id', 'avatar', 'plan',
                'daily_limit', 'monthly_limit', 'is_paused', 'paused_reason',
            ]);
        });
    }
};
