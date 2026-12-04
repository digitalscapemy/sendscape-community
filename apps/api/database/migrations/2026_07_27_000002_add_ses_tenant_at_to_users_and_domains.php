<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * SES tenant stamps. users.ses_tenant_at = the user's tenant exists in
     * SES; domains.ses_tenant_at = this identity is associated with the
     * owner's tenant. Null = not yet configured; healed by verify() and the
     * ses:sync-tenants command. Sends only carry TenantName when BOTH are set.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('ses_tenant_at')->nullable();
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('ses_tenant_at')->nullable()->after('ses_notifications_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ses_tenant_at');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('ses_tenant_at');
        });
    }
};
