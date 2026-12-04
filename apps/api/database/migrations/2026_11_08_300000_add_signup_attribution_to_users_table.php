<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where each account came from, captured at signup (App\Support\SignupAttribution):
 * a classified channel (meta_ads, google_ads, chatgpt_ads, organic_search,
 * social, ...), the platform behind it (linkedin, x, threads, google, ...),
 * and the raw first/last touch both were derived from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('signup_channel', 32)->nullable()->after('signup_visitor');
            $table->string('signup_platform', 64)->nullable()->after('signup_channel');
            $table->json('signup_attribution')->nullable()->after('signup_platform');
            $table->index('signup_channel');
            $table->index('signup_platform');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['signup_channel']);
            $table->dropIndex(['signup_platform']);
            $table->dropColumn(['signup_channel', 'signup_platform', 'signup_attribution']);
        });
    }
};
