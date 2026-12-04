<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The public API grew cc/bcc, reply-to lists, custom headers, attachments and
 * tags. to_address keeps the first To (it is indexed and drives the dashboard
 * search); everything else lands in json columns that are presented, never
 * queried into - except tags, which are a name => value map so a filter is a
 * plain JSON path on both SQLite and Postgres. attachments carries metadata
 * only (filename, content type, size) - never content.
 *
 * (user_id, id) backs the public list endpoint's keyset pagination.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->json('recipients')->nullable();
            $table->json('reply_to')->nullable();
            $table->json('tags')->nullable();
            $table->json('headers')->nullable();
            $table->json('attachments')->nullable();
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'id']);
            $table->dropColumn(['recipients', 'reply_to', 'tags', 'headers', 'attachments']);
        });
    }
};
