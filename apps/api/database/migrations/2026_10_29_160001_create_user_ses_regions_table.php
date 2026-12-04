<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * SES tenants, their configuration-set association and their suppression
 * scope are REGIONAL. users.ses_tenant_at / ses_config_set /
 * ses_suppression_scope keep holding the stamps for the default region (every
 * tenant that exists today); this table holds the same three stamps for each
 * additional region a user has a domain in. User::sesStamps() reads both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_ses_regions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('region', 32);
            $table->timestamp('tenant_at')->nullable();
            $table->string('config_set', 64)->nullable();
            $table->string('suppression_scope', 16)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'region']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_ses_regions');
    }
};
