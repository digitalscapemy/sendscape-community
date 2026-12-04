<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The NAME of the SES configuration set associated with this
            // user's tenant (not a timestamp: a stale stamp after a rename
            // would make every tenant send fail). Sends carry TenantName AND
            // ConfigurationSetName only when this equals the configured set.
            $table->string('ses_config_set', 64)->nullable()->after('ses_tenant_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ses_config_set');
        });
    }
};
