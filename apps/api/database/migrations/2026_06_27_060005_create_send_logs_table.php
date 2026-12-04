<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('send_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();

            $table->string('ses_message_id')->nullable()->index();
            $table->string('from_address');
            $table->string('to_address')->index();
            $table->string('subject')->nullable();
            $table->string('channel')->default('api');      // api|smtp
            // accepted -> SES took it; then delivered|bounced|complained via SNS.
            $table->string('status')->default('accepted')->index();
            $table->text('error')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('send_logs');
    }
};
