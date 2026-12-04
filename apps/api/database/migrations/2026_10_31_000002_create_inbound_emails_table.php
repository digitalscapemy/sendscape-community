<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per (received message, customer domain it was addressed to). A
 * message to two of an account's domains is two rows, each managed by its own
 * domain's settings. Dropped messages (address not accepted, over quota,
 * virus) keep a row with no body so the customer can see what was refused.
 *
 * Bodies are stored capped. The raw message (and every attachment as
 * its own object) lives in object storage: `storage` says where (s3 - the
 * bucket SES writes to - or r2 when the superadmin connected Cloudflare R2),
 * `storage_key` is the raw message's key. Downloads are presigned URLs straight
 * to that storage - file bytes never pass through our servers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain', 253);
            // SES's id for the received message (also the S3 object name).
            $table->string('ses_message_id', 128);
            $table->string('message_id', 998)->nullable();
            // received | dropped
            $table->string('status', 16);
            $table->string('drop_reason', 32)->nullable();
            $table->string('from_address', 320)->nullable();
            $table->string('from_name', 255)->nullable();
            $table->json('to');
            $table->json('cc')->nullable();
            $table->json('reply_to')->nullable();
            // The envelope recipients on THIS domain (what MX delivered to).
            $table->json('recipients');
            $table->string('subject', 998)->nullable();
            $table->longText('text_body')->nullable();
            $table->longText('html_body')->nullable();
            $table->boolean('body_truncated')->default(false);
            $table->json('headers')->nullable();
            $table->json('attachments')->nullable();
            $table->string('storage', 8)->nullable();
            $table->string('storage_key', 512)->nullable();
            $table->unsignedInteger('size_bytes')->default(0);
            $table->string('spam_verdict', 16)->nullable();
            $table->string('virus_verdict', 16)->nullable();
            $table->string('spf_verdict', 16)->nullable();
            $table->string('dkim_verdict', 16)->nullable();
            $table->string('dmarc_verdict', 16)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();

            // SNS is at-least-once: one row per message per domain, ever.
            $table->unique(['ses_message_id', 'domain_id']);
            $table->index(['user_id', 'id']);
            $table->index(['domain_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_emails');
    }
};
