<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Storage - the third plan dimension, beside transactional and marketing.
 * It caps the bytes an account holds in MCP uploads (hosted images plus
 * temporary attachments). Bought and renewed exactly like a marketing plan;
 * the operator creates the paid tiers in superadmin > Plans. Only the free
 * sentinel is seeded: 100 MB.
 *
 * The users columns mirror marketing_* one for one (see PlanDimension).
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
        if (Schema::hasTable('plans')) {
            Schema::table('plans', function (Blueprint $table) {
                // Storage-only allowance, in MB.
                $table->unsignedInteger('storage_limit_mb')->nullable();
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('storage_plan', 50)->default('free');
            $table->unsignedInteger('storage_limit_mb')->default(100);
            $table->boolean('storage_limits_overridden')->default(false);
            $table->timestamp('storage_plan_expires_at')->nullable();
            $table->timestamp('storage_plan_cancelled_at')->nullable();
            $table->timestamp('storage_last_renewal_reminder_at')->nullable();
            $table->string('storage_scheduled_plan', 64)->nullable();
            $table->unsignedInteger('storage_price_cents')->nullable();
            $table->string('storage_price_currency', 3)->nullable();
        });

        if (Schema::hasTable('plans')) {
            $now = now();
            DB::table('plans')->insert([
                'kind' => 'storage',
                'key' => 'free',
                'label' => 'Free',
                'price_cents' => 0,
                'price_usd_cents' => 0,
                'storage_limit_mb' => 100,
                'sort_order' => 0,
                'is_public' => true,
                'is_featured' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('plans')) {
            DB::table('plans')->where('kind', 'storage')->delete();
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'storage_plan', 'storage_limit_mb', 'storage_limits_overridden', 'storage_plan_expires_at',
                'storage_plan_cancelled_at', 'storage_last_renewal_reminder_at', 'storage_scheduled_plan',
                'storage_price_cents', 'storage_price_currency',
            ]);
        });

        if (Schema::hasTable('plans')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->dropColumn('storage_limit_mb');
            });
        }
    }
};
