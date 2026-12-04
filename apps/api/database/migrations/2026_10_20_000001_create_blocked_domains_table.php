<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator-maintained domain blocklist (DomainBlocklist). One row blocks the
 * domain AND every subdomain of it, for both signup email addresses and
 * sending domains - the runtime complement to the shipped
 * resources/data/disposable-domains.txt, for abuse that cannot wait for a deploy.
 *
 * Not user-owned, so deliberately absent from AccountPurger and
 * AccountIsolationTest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blocked_domains', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 255)->unique();
            $table->string('reason', 255)->nullable();
            $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_domains');
    }
};
