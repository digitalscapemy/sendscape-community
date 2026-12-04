<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SES email identities are account-wide, so a domain one tenant has verified
 * reports "verified" for every tenant. This partial unique index enforces at
 * the storage layer that at most ONE live row per domain can be in the
 * `verified` state - the app-level check in DomainController::verify() is the
 * friendly gate, this is the race backstop. Pending/soft-deleted rows are
 * unconstrained (multiple tenants may still *add* the same domain; only one
 * can ever flip to verified and send).
 *
 * Partial-index WHERE syntax is supported by both SQLite (local) and Postgres
 * (prod).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "CREATE UNIQUE INDEX domains_verified_unique ON domains (domain) ".
            "WHERE verification_status = 'verified' AND deleted_at IS NULL"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS domains_verified_unique');
    }
};
