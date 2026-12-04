<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tombstone marker for self-service account deletion.
 *
 * A purged account only keeps its row when it has payments to anchor: invoices
 * must outlive the account for tax retention and payments.user_id is
 * cascadeOnDelete, so the row stays and everything identifying on it is
 * scrubbed instead. Accounts that never paid are deleted outright.
 *
 * Deliberately NOT Laravel's SoftDeletes: a global scope would silently hide
 * the row from AuthController::login and from the unique-email check, which is
 * exactly the behaviour we don't want. This stamp is checked explicitly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('purged_at')->nullable()->after('ses_tenant_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('purged_at');
        });
    }
};
