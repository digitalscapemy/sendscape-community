<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The once-only rail for platform notifications.
     *
     * The unique index IS the guard: insertOrIgnore returning 0 rows means
     * "already sent", which is atomic against a double scheduler run and a
     * queue retry alike - the same trick broadcast_recipients' unique
     * (broadcast_id, email) index already uses for send idempotency.
     *
     * A last_*_at column per event was the alternative. It works for renewal
     * reminders because renewal has exactly one natural anchor, but there are
     * ten-plus events here with heterogeneous scopes (a billing period, a
     * calendar day, a domain id, a broadcast id) - that would be ten columns
     * and ten bespoke inequality guards. This also doubles as the "what did
     * you send me" trail PDPA likes.
     */
    public function up(): void
    {
        Schema::create('notification_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 64);

            // The scope of the "once": a period key (QuotaCounter::monthKey),
            // an entity ("domain:12", "broadcast:8"), a calendar bucket, or a
            // device fingerprint for the new-sign-in alert.
            $table->string('dedupe_key', 64);
            $table->timestamp('sent_at');

            $table->unique(['user_id', 'event_key', 'dedupe_key']);
            $table->index(['user_id', 'event_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_sends');
    }
};
