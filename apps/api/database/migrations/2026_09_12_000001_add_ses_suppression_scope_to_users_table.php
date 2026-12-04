<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // TENANT once SES confirmed this user's tenant runs its own
            // suppression list (PutTenantSuppressionAttributes, stamped by
            // TenantProvisioner). Null = the shared account-level list, which
            // is where every bounce went before 2026-09-12 - and why one
            // customer's bounces blocked the address for every other customer.
            $table->string('ses_suppression_scope', 8)->nullable()->after('ses_config_set');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ses_suppression_scope');
        });
    }
};
