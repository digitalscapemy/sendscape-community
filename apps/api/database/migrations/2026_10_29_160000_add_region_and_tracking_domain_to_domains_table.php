<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A domain's SES region (fixed at creation - its identity, DKIM keys and
 * tenant association live there) plus the optional custom click-tracking
 * subdomain and the per-domain configuration set that carries it. Every
 * existing row lives in the region the platform always used (SES_REGION).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->string('region', 32)->default(config('services.ses.region') ?: 'ap-southeast-1')->after('domain');
            $table->string('tracking_subdomain', 63)->nullable()->after('mail_from_status');
            $table->string('tracking_status', 16)->nullable()->after('tracking_subdomain');
            $table->string('ses_config_set', 64)->nullable()->after('tracking_status');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn(['region', 'tracking_subdomain', 'tracking_status', 'ses_config_set']);
        });
    }
};
