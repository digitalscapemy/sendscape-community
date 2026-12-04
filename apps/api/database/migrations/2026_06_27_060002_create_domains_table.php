<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('domain');

            // SES identity state. DKIM is signed by SES; these CNAME tokens
            // are shown to the customer to add to their DNS.
            $table->json('dkim_tokens')->nullable();
            $table->string('mail_from_domain')->nullable();
            $table->string('verification_status')->default('pending'); // pending|verified|failed
            $table->string('dkim_status')->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->boolean('sending_enabled')->default(false);
            $table->timestamp('last_checked_at')->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'domain']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domains');
    }
};
