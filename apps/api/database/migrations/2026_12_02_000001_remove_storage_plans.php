<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the Storage plan dimension added by 2026_11_08_100002_add_storage_plans.
 * MCP uploads stay; they now share one fixed cap (UploadStorage) instead of a
 * per-account plan.
 *
 * Refuses to run while any account still pays for storage: dropping the
 * columns would silently end a paying customer's plan. Resolve those accounts
 * first (refund / move to free from superadmin) and migrate again.
 */
/*
 * Self-hosted installs (Sendscape Community) have no billing tables; the
 * parts touching them are guarded with Schema::hasTable so this migration
 * runs everywhere. On Cloud the package's billing migrations sort before it.
 */
return new class extends Migration
{
    private const USER_COLUMNS = [
        'storage_plan', 'storage_limit_mb', 'storage_limits_overridden', 'storage_plan_expires_at',
        'storage_plan_cancelled_at', 'storage_last_renewal_reminder_at', 'storage_scheduled_plan',
        'storage_price_cents', 'storage_price_currency',
    ];

    public function up(): void
    {
        $this->assertNoPayingStorageCustomers();

        // A checkout still open for a storage plan would, if paid later, fall
        // through to the transactional activator. Close them out.
        if (Schema::hasTable('payments')) {
            DB::table('payments')
                ->where('type', 'storage')
                ->whereIn('status', ['created', 'pending'])
                ->update(['status' => 'expired']);
        }

        if (Schema::hasTable('plans')) {
            DB::table('plans')->where('kind', 'storage')->delete();
        }

        // Operator overrides of the storage.* emails (no row = shipped default).
        if (Schema::hasTable('platform_email_templates')) {
            DB::table('platform_email_templates')->where('key', 'like', 'storage.%')->delete();
        }

        if (Schema::hasColumn('users', 'storage_plan')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn(self::USER_COLUMNS);
            });
        }

        if (Schema::hasTable('plans') && Schema::hasColumn('plans', 'storage_limit_mb')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->dropColumn('storage_limit_mb');
            });
        }

        // Catalog snapshot is cached forever; the key is bumped in PlanCatalog
        // but clear the old shape too so a rollback is not served stale rows.
        cache()->forget('plans:catalog:v5');
    }

    public function down(): void
    {
        if (Schema::hasTable('plans')) {
            Schema::table('plans', function (Blueprint $table) {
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

    private function assertNoPayingStorageCustomers(): void
    {
        $paying = Schema::hasColumn('users', 'storage_plan')
            ? DB::table('users')->where('storage_plan', '!=', 'free')->pluck('id')->all()
            : [];

        // stripe_subscriptions.kind holds transactional | marketing | storage;
        // terminal statuses mirror StripeSubscription::TERMINAL.
        $subscriptions = Schema::hasTable('stripe_subscriptions')
            ? DB::table('stripe_subscriptions')
                ->where('kind', 'storage')
                ->whereNotIn('status', ['canceled', 'incomplete_expired'])
                ->pluck('user_id')->all()
            : [];

        if ($paying === [] && $subscriptions === []) {
            return;
        }

        throw new RuntimeException(
            'Cannot remove storage plans: accounts still hold a paid storage plan or a live storage subscription '
            .'(plan: user ids ['.implode(',', $paying).']; stripe subscription: user ids ['.implode(',', array_unique($subscriptions)).']). '
            .'Move them to free / cancel the subscription first, then run the migration again.'
        );
    }
};
