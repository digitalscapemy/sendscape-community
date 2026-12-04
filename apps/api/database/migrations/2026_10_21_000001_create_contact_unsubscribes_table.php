<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers an unsubscribe after its contact row is deleted, so deleting an
 * unsubscribed contact and re-importing the same CSV can no longer mail
 * someone who opted out. While the contact exists, contacts.unsubscribed_at
 * is still the source of truth; this table is written at delete time only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_unsubscribes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->timestamp('unsubscribed_at');
            $table->timestamps();

            $table->unique(['user_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_unsubscribes');
    }
};
