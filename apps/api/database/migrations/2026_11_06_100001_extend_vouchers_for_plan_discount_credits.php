<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vouchers grow from one kind (a temporary limit boost) to four:
 *   boost    - raised daily/monthly limits, for N days or permanently
 *   plan     - a paid plan for free until a fixed date or for N days
 *   discount - % or fixed USD off the next N plan payments, or every one
 *   credits  - a one-off credit grant into the wallet
 *
 * Every value is still SNAPSHOTTED onto the redemption, so editing a voucher
 * never changes what an existing redeemer got. Existing rows are boosts.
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
        if (Schema::hasTable('vouchers')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->string('type', 16)->default('boost')->after('code');

                // Distribution / eligibility.
                $table->boolean('new_customers_only')->default(false);
                $table->boolean('is_secret')->default(false);
                $table->timestamp('starts_at')->nullable();
                $table->json('allowed_email_domains')->nullable();
                $table->json('allowed_emails')->nullable();
                // ISO country codes and/or region keys (App\Support\Regions).
                $table->json('allowed_countries')->nullable();
                $table->json('allowed_regions')->nullable();

                // plan
                $table->string('grant_kind', 20)->nullable();
                $table->string('grant_plan', 50)->nullable();
                $table->timestamp('grant_until')->nullable();

                // discount
                $table->string('discount_kind', 20)->nullable(); // transactional|marketing|both
                $table->unsignedTinyInteger('discount_percent')->nullable();
                $table->unsignedInteger('discount_amount_cents')->nullable(); // USD
                $table->unsignedInteger('discount_payments')->nullable(); // null = every payment

                // credits (USD)
                $table->unsignedInteger('credit_amount_cents')->nullable();
            });
        }

        // Only boosts carry limits; null duration = a permanent boost or a
        // fixed-date plan grant.
        if (Schema::hasTable('vouchers')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->unsignedInteger('daily_limit')->nullable()->change();
                $table->unsignedInteger('monthly_limit')->nullable()->change();
                $table->unsignedSmallInteger('duration_days')->nullable()->change();
            });
        }

        if (Schema::hasTable('voucher_redemptions')) {
            Schema::table('voucher_redemptions', function (Blueprint $table) {
                $table->string('type', 16)->default('boost')->after('user_id');
                $table->timestamp('revoked_at')->nullable();
                $table->string('grant_kind', 20)->nullable();
                $table->string('grant_plan', 50)->nullable();
                $table->string('discount_kind', 20)->nullable();
                $table->unsignedTinyInteger('discount_percent')->nullable();
                $table->unsignedInteger('discount_amount_cents')->nullable();
                $table->string('discount_currency', 3)->nullable();
                // null = applies to every payment (permanent discount)
                $table->unsignedInteger('discount_payments_remaining')->nullable();
                $table->json('discount_plans')->nullable();
                $table->string('stripe_coupon_id')->nullable();
                $table->unsignedInteger('credit_amount_cents')->nullable();
                $table->index(['user_id', 'type']);
            });
        }

        if (Schema::hasTable('voucher_redemptions')) {
            Schema::table('voucher_redemptions', function (Blueprint $table) {
                $table->unsignedInteger('daily_limit')->nullable()->change();
                $table->unsignedInteger('monthly_limit')->nullable()->change();
                // null = permanent
                $table->timestamp('expires_at')->nullable()->change();
            });
        }

        // A promo that came with a signup waits here until the address is
        // verified (App\Support\PendingPromo).
        Schema::table('users', function (Blueprint $table) {
            $table->string('pending_promo_code', 32)->nullable();
        });

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                // Price before a promo discount; the price lock reads this so a
                // three-month discount can never become a permanent one.
                $table->unsignedInteger('list_amount_cents')->nullable();
                $table->unsignedInteger('discount_cents')->nullable();
                $table->foreignId('voucher_redemption_id')->nullable()->constrained()->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropConstrainedForeignId('voucher_redemption_id');
                $table->dropColumn(['list_amount_cents', 'discount_cents']);
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('pending_promo_code');
        });

        if (Schema::hasTable('voucher_redemptions')) {
            Schema::table('voucher_redemptions', function (Blueprint $table) {
                $table->dropIndex(['user_id', 'type']);
                $table->dropColumn([
                    'type', 'revoked_at', 'grant_kind', 'grant_plan', 'discount_kind', 'discount_percent',
                    'discount_amount_cents', 'discount_currency', 'discount_payments_remaining',
                    'discount_plans', 'stripe_coupon_id', 'credit_amount_cents',
                ]);
            });
        }

        if (Schema::hasTable('vouchers')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->dropColumn([
                    'type', 'new_customers_only', 'is_secret', 'starts_at', 'allowed_email_domains',
                    'allowed_emails', 'allowed_countries', 'allowed_regions', 'grant_kind', 'grant_plan', 'grant_until', 'discount_kind',
                    'discount_percent', 'discount_amount_cents', 'discount_payments', 'credit_amount_cents',
                ]);
            });
        }
    }
};
