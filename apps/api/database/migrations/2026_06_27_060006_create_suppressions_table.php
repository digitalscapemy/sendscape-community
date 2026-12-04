<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppressions', function (Blueprint $table) {
            $table->id();
            // user_id null = account-wide suppression (applies to everyone).
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('address')->index();
            $table->string('reason'); // bounce|complaint|manual
            $table->text('detail')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppressions');
    }
};
