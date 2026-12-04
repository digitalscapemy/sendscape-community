<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a dashboard session was STARTED.
     *
     * Recorded once, at the token creation site. Sanctum already maintains
     * last_used_at per request; deliberately not refreshing the IP there too -
     * that would be a database write on every authenticated request (several
     * per page) purely to keep a display field fresh, and trustProxies(at: '*')
     * means the value is only ever as good as the proxy's X-Forwarded-For.
     */
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('ip_address', 45)->nullable()->after('last_used_at'); // 45 = IPv6
            $table->string('user_agent', 255)->nullable()->after('ip_address');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn(['ip_address', 'user_agent']);
        });
    }
};
