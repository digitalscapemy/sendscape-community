<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Inbound (receiving) settings, per domain. Each domain is managed on its
 * own: on/off, which addresses it accepts, which webhook endpoints hear
 * about it. inbound_dkim_tokens only exists when the domain sends from a
 * region other than the inbound region - SES needs the identity verified
 * there too, and Easy DKIM tokens are per region.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->boolean('inbound_enabled')->default(false);
            // pending (MX not seen yet) | verified | failed
            $table->string('inbound_status', 16)->nullable();
            $table->timestamp('inbound_checked_at')->nullable();
            $table->json('inbound_dkim_tokens')->nullable();
            $table->boolean('inbound_identity_verified')->default(false);
            // MX records on the root that are not ours, last time we looked.
            $table->json('inbound_foreign_mx')->nullable();
            // catch_all | addresses
            $table->string('inbound_mode', 16)->default('catch_all');
            $table->json('inbound_addresses')->nullable();
            // null = every endpoint subscribed to email.received
            $table->json('inbound_endpoint_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn([
                'inbound_enabled', 'inbound_status', 'inbound_checked_at', 'inbound_dkim_tokens',
                'inbound_identity_verified', 'inbound_foreign_mx', 'inbound_mode', 'inbound_addresses',
                'inbound_endpoint_ids',
            ]);
        });
    }
};
