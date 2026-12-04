<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every "we updated our policy" email run - proof that notice was given.
 * The per-user once-only claim lives in notification_sends (policy.updated).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_announcements', function (Blueprint $table) {
            $table->id();
            $table->string('policy', 32);
            $table->string('version', 32);
            $table->text('summary');
            $table->unsignedInteger('recipients')->default(0);
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['policy', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_announcements');
    }
};
