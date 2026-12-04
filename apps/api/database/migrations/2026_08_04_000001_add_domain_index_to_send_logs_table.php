<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Emails page can now filter by domain and date range. Postgres does
     * not index a foreign key automatically, so without this the domain filter
     * scans every row the account has ever sent.
     */
    public function up(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->index(['user_id', 'domain_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('send_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'domain_id', 'created_at']);
        });
    }
};
