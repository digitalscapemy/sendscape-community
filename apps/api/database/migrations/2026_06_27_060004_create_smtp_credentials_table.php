<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smtp_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label')->nullable();

            // Username is shown to the customer; password is shown once then
            // stored hashed. The Node SMTP daemon authenticates against these
            // via the internal API.
            $table->string('username')->unique();
            $table->string('password_hash');
            $table->boolean('active')->default(true);
            $table->timestamp('last_used_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smtp_credentials');
    }
};
