<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Pro-rated upgrades and end-of-period downgrades.
 *
 * payments.proration: a snapshot of the PlanChange quote a pro-rated upgrade
 * was charged from (from_plan, from_expires_at, days_left, days_in_period,
 * old/new price). Its presence is what tells PlanActivator to keep the
 * current expiry and quota anchor instead of starting a new period.
 *
 * users.scheduled_plan / marketing_scheduled_plan: a downgrade the customer
 * asked for, applied at the next renewal. Null = no change pending.
 */
/*
 * Self-hosted installs (Sendscape Community) have no billing tables; the
 * parts touching them are guarded with Schema::hasTable so this migration
 * runs everywhere. On Cloud the package's billing migrations sort before it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->json('proration')->nullable();
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('scheduled_plan', 64)->nullable();
            $table->string('marketing_scheduled_plan', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropColumn('proration');
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['scheduled_plan', 'marketing_scheduled_plan']);
        });
    }
};
