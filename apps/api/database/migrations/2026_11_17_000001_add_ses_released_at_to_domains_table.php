<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When domains:release-suspended took this row's identity out of SES (the
 * account had been suspended past the grace period). The row stays on the
 * account; NULL again once the identity is re-created on the next check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('ses_released_at')->nullable()->after('auto_delete_at');
            $table->index('ses_released_at');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropIndex(['ses_released_at']);
            $table->dropColumn('ses_released_at');
        });
    }
};
