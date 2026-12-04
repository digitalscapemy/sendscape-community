<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Stored lowercase+trimmed; the unique index doubles as the
            // per-user dedupe rail and the user-scoped lookup index.
            $table->string('email');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();

            // Null = subscribed. Marketing unsubscribes live HERE, never in
            // suppressions - an unsubscribed contact must still receive
            // transactional mail (password resets etc.).
            $table->timestamp('unsubscribed_at')->nullable();

            // Opaque per-contact token for List-Unsubscribe links and the
            // public unsubscribe page. Non-expiring by design - unsubscribe
            // links in old emails must keep working.
            $table->string('unsubscribe_token', 64)->unique();

            $table->timestamps();

            $table->unique(['user_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
