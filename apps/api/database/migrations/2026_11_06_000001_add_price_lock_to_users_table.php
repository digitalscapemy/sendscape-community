<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Price lock (grandfathering). A subscriber keeps paying the price they
 * signed up at for as long as they keep the plan: a re-price in superadmin
 * reaches only NEW subscriptions (first purchase, plan change, comeback
 * after the plan lapsed to free). See App\Support\PlanPricing.
 *
 * Backfilled from each paid subscriber's latest paid payment for the plan
 * they are on, so the re-price migration that follows cannot touch what
 * existing customers pay. Accounts on a paid plan with no such payment
 * (comp plans set by an operator) get no lock and pay the catalog price if
 * they ever buy.
 */
/*
 * Self-hosted installs (Sendscape Community) have no billing tables; the
 * parts touching them are guarded with Schema::hasTable so this migration
 * runs everywhere. On Cloud the package's billing migrations sort before it.
 */
return new class extends Migration
{
    /** kind => [payment type, users plan column, price column, currency column] */
    protected const DIMENSIONS = [
        ['plan', 'plan', 'plan_price_cents', 'plan_price_currency'],
        ['marketing', 'marketing_plan', 'marketing_price_cents', 'marketing_price_currency'],
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('plan_price_cents')->nullable();
            $table->string('plan_price_currency', 3)->nullable();
            $table->unsignedInteger('marketing_price_cents')->nullable();
            $table->string('marketing_price_currency', 3)->nullable();
        });

        if (Schema::hasTable('payments')) {
            foreach (self::DIMENSIONS as [$type, $planColumn, $priceColumn, $currencyColumn]) {
                DB::table('users')->where($planColumn, '!=', 'free')->orderBy('id')
                    ->select(['id', $planColumn])
                    ->chunkById(500, function ($users) use ($type, $planColumn, $priceColumn, $currencyColumn) {
                        foreach ($users as $user) {
                            $payment = DB::table('payments')
                                ->where('user_id', $user->id)
                                ->where('type', $type)
                                ->where('plan', $user->{$planColumn})
                                ->where('status', 'paid')
                                ->where('amount_cents', '>', 0)
                                ->orderByDesc('paid_at')->orderByDesc('id')
                                ->first(['amount_cents', 'currency']);

                            if ($payment) {
                                DB::table('users')->where('id', $user->id)->update([
                                    $priceColumn => $payment->amount_cents,
                                    $currencyColumn => $payment->currency ?: 'MYR',
                                ]);
                            }
                        }
                    });
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['plan_price_cents', 'plan_price_currency', 'marketing_price_cents', 'marketing_price_currency']);
        });
    }
};
