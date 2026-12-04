<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();

            // draft | sending | sent | failed (string, not a DB enum - portable
            // across SQLite dev and Postgres prod).
            $table->string('status')->default('draft');

            $table->string('from_address')->nullable();
            $table->string('from_name')->nullable();
            $table->string('reply_to')->nullable();
            $table->string('subject')->nullable();
            $table->longText('html')->nullable();
            // rich | html - which compose tab authored the content, so drafts
            // reopen in the right editor.
            $table->string('editor_mode')->default('rich');

            // all | groups; selected groups live in broadcast_contact_group.
            // The audience is resolved into broadcast_recipients at send time.
            $table->string('audience_type')->default('all');

            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('broadcast_contact_group', function (Blueprint $table) {
            $table->foreignId('broadcast_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_group_id')->constrained()->cascadeOnDelete();

            $table->unique(['broadcast_id', 'contact_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_contact_group');
        Schema::dropIfExists('broadcasts');
    }
};
