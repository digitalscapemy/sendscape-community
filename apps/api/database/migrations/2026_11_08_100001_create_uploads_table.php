<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files an AI assistant (or the customer) put on Sendscape so a send can use
 * them: `attachment` uploads are temporary (attached by upload_id, pruned
 * after a few days); `image` uploads become permanent public URLs for
 * <img src> in email bodies and broadcasts. See App\Services\UploadStorage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uploads', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // attachment | image
            $table->string('status', 16)->default('pending'); // pending | ready
            $table->string('storage', 8); // r2 | s3
            $table->string('storage_key', 255);
            // Capability token for the browser upload page (single use).
            $table->string('token', 64)->unique();
            $table->timestamp('token_expires_at');
            $table->string('filename', 255);
            $table->string('content_type', 78)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('declared_size')->nullable();
            $table->string('sha256', 64)->nullable();
            // Set on a ready image: served at /i/{public_key}.{ext}.
            $table->string('public_key', 64)->nullable()->unique();
            $table->string('source', 16)->default('put'); // put | browser | url
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'kind', 'status']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uploads');
    }
};
