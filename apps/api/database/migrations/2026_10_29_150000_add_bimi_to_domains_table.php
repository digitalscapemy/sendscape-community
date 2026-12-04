<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            // BIMI sender logo. The SVG lives in the DB (containers are
            // stateless, same call as users.avatar) and is served publicly at
            // /api/bimi/{token}.svg - the token keeps the URL unguessable.
            $table->text('bimi_logo_svg')->nullable()->after('track_clicks');
            $table->string('bimi_logo_token', 40)->nullable()->unique()->after('bimi_logo_svg');
            $table->string('bimi_vmc_url', 2048)->nullable()->after('bimi_logo_token');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropUnique(['bimi_logo_token']);
            $table->dropColumn(['bimi_logo_svg', 'bimi_logo_token', 'bimi_vmc_url']);
        });
    }
};
