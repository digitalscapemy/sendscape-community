<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where each account was created from.
 *
 * Until now the signup IP was only kept on two side channels - the newsletter
 * consent row, and the referral row - so an account that ticked neither left
 * nothing to correlate. That is exactly the account a spam run creates, which
 * made bulk triage impossible. Indexed because the only query that matters is
 * "show me the other accounts from this address".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('signup_ip', 45)->nullable()->after('avatar');
            $table->index('signup_ip');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['signup_ip']);
            $table->dropColumn('signup_ip');
        });
    }
};
