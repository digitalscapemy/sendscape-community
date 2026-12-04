<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            // audience_type gains `segment`. A deleted segment nulls this and
            // the broadcast then has no audience (a 422 at send, never a blast
            // to everyone).
            $table->foreignId('segment_id')->nullable()->after('audience_type')->constrained('contact_segments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('segment_id');
        });
    }
};
