<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Superadmin > SES accounts: the AWS accounts we send through.
 *
 * Row #1 is the account we already send from: it keeps reading the env keys
 * (uses_env_credentials), so nothing about sending changes. Further accounts
 * carry their own keys, encrypted at rest. Domains are not routed to other
 * accounts yet - this is the registry and its live health check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ses_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('aws_account_id', 12)->nullable();
            // What this account is for: main (trusted senders) or probation.
            $table->string('purpose', 20)->default('main');
            $table->boolean('uses_env_credentials')->default(false);
            $table->text('access_key_id')->nullable();
            $table->text('secret_access_key')->nullable();
            $table->boolean('is_default')->default(false);
            $table->text('notes')->nullable();
            $table->json('last_check')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        DB::table('ses_accounts')->insert([
            'name' => 'Main',
            'aws_account_id' => config('services.ses.account_id') ?: null,
            'purpose' => 'main',
            'uses_env_credentials' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ses_accounts');
    }
};
