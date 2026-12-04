<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Prepaid MYR credit in sen. Written only via forceFill inside
            // WalletService transactions - never fillable, never client input.
            $table->unsignedInteger('wallet_balance_cents')->default(0)->after('domain_limit');
            $table->boolean('auto_renew')->default(false)->after('wallet_balance_cents');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['wallet_balance_cents', 'auto_renew']);
        });
    }
};
