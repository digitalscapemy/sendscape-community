<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The emailed six-digit code that replaces the signed link as the way an
 * address is proven. One live code per user: issuing a new one overwrites the
 * old, so these three columns are the whole state.
 *
 * The code is stored as an HMAC, never in clear - a database read must not be
 * enough to verify someone else's address. `sent_at` drives both the expiry
 * and the resend cooldown; `attempts` caps guessing per code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email_verification_code', 64)->nullable()->after('email_verified_at');
            $table->timestamp('email_verification_sent_at')->nullable()->after('email_verification_code');
            $table->unsignedSmallInteger('email_verification_attempts')->default(0)->after('email_verification_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email_verification_code', 'email_verification_sent_at', 'email_verification_attempts']);
        });
    }
};
