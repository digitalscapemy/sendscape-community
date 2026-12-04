<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();

            // Lowercased and trimmed, like contacts.email. Deliberately NOT
            // globally unique: two accounts may invite the same person.
            $table->string('email');
            $table->string('role', 20);

            // sha256 of the emailed secret - the same contract as api_keys.hash.
            // The plaintext exists only in the invite link, never in our database.
            $table->string('token_hash', 64)->unique();

            // No expiry cron: "live" is simply expires_at > now(), mirroring
            // voucher_redemptions.
            $table->timestamp('expires_at');
            $table->timestamps();

            // At most one live invite per address per account. A plain
            // composite unique index is correct because the row is DELETED on
            // accept, revoke and decline - a partial index (WHERE accepted_at
            // IS NULL) would be Postgres-only, and migrations stay portable.
            // The surviving record of an accepted invite is
            // memberships.invited_by_id + accepted_at.
            $table->unique(['account_user_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
