<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sending identities held by Sendscape itself rather than by the provider:
 * the SMTP driver's per-domain DKIM keys. Keyed by domain NAME, like an SES
 * identity, so a restored or transferred domain keeps its key. Unused on the
 * SES driver (SES holds the keys there).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transport_identities', function (Blueprint $table) {
            $table->id();
            $table->string('driver', 16);
            $table->string('domain');
            $table->string('dkim_selector', 63);
            $table->text('dkim_public_key');
            $table->text('dkim_private_key');
            $table->timestamp('dkim_verified_at')->nullable();
            $table->timestamps();

            $table->unique(['driver', 'domain']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_identities');
    }
};
