<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permanent signup bans, keyed by a hash of the normalised address.
 *
 * A hash rather than the address itself: the account behind it is usually
 * purged, and AccountPurger scrubs the email precisely so we stop holding it.
 * The hash is enough to refuse the address again without keeping it in clear.
 * `email_hint` is a masked form (jo***@gmail.com) so the operator list is
 * still readable.
 *
 * Not user-owned - it must OUTLIVE the account - so it is deliberately absent
 * from AccountPurger and AccountIsolationTest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banned_emails', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64)->unique();
            $table->string('email_hint', 255);
            $table->string('reason', 255)->nullable();
            $table->foreignId('banned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banned_emails');
    }
};
