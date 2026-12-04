<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator overrides for Sendscape's own emails. One row per customised
 * template key; no row means the shipped default (App\Support\PlatformTemplates)
 * applies, so deleting a row is "reset to default".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_email_templates', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('subject', 255)->nullable();
            $table->string('preheader', 255)->nullable();
            $table->longText('html')->nullable();
            $table->boolean('enabled')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_email_templates');
    }
};
