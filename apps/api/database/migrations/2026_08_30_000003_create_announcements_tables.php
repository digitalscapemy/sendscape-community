<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sendscape's own product announcements to its own users.
     *
     * Deliberately NOT the Broadcasts machinery. Reusing it would mean
     * creating real `contacts` rows for every Sendscape user under an operator
     * account - rows the CUSTOMER unsubscribe path could then reach, inverting
     * the isolation that path exists to protect - and it would attribute
     * newsletter volume to the operator's SES tenant, reputation denominator
     * and marketing quota, polluting the exact numbers SuppressionService and
     * the superadmin stats depend on.
     *
     * Sends go through PlatformMailer instead, so they inherit the opt-in
     * check, the purged guard and the once-only claim for free.
     */
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users');
            $table->string('subject');
            $table->text('html');
            $table->string('status')->default('draft'); // draft|sending|sent|failed
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('announcement_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('pending'); // pending|sent|skipped
            $table->timestamps();

            // Retry idempotency, exactly like broadcast_recipients' unique
            // (broadcast_id, email): a re-run snapshot is a no-op.
            $table->unique(['announcement_id', 'user_id']);
            $table->index(['announcement_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_recipients');
        Schema::dropIfExists('announcements');
    }
};
