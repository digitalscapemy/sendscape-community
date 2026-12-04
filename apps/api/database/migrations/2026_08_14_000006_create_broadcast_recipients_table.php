<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcast_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_id')->constrained()->cascadeOnDelete();
            // Contact may be deleted later; the email snapshot keeps history.
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email');

            // Fan-out outcome only: pending | sent | failed | skipped.
            // Delivery lifecycle (delivered/bounced/complained) lives on the
            // linked send_logs row - one SendLog per recipient means the
            // existing SNS webhook tracks per-recipient delivery for free.
            $table->string('status')->default('pending');
            $table->foreignId('send_log_id')->nullable()->constrained()->nullOnDelete();
            $table->string('error')->nullable();

            $table->timestamps();

            // Dedupe at snapshot time AND retry idempotency for the fan-out.
            $table->unique(['broadcast_id', 'email']);
            $table->index(['broadcast_id', 'status']);
            $table->index('send_log_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_recipients');
    }
};
