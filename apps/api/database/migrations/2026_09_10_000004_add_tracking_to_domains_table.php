<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            // Per-domain open/click tracking, OFF by default: rewriting links
            // and adding a pixel to transactional mail is the customer's call.
            // Sent as a per-message override on every send that carries the
            // configuration set. Defaults restated in Domain::$attributes.
            $table->boolean('track_opens')->default(false)->after('sending_enabled');
            $table->boolean('track_clicks')->default(false)->after('track_opens');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn(['track_opens', 'track_clicks']);
        });
    }
};
