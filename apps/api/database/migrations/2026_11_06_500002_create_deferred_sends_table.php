<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messages accepted while their region was at its SES rate or 24-hour
 * quota (App\Services\RegionThrottle). The send_logs row says `queued`;
 * this row holds the provider call - content and attachments, encrypted -
 * until App\Jobs\DeliverDeferredSend hands it to SES, then it is deleted.
 * User-owned: AccountPurger deletes these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deferred_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('domain_id');
            $table->unsignedBigInteger('send_log_id')->index();
            $table->string('region', 32);
            $table->string('class', 16);
            $table->unsignedInteger('units');
            $table->boolean('quota_reserved');
            $table->longText('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamps();
            $table->index(['region', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deferred_sends');
    }
};
