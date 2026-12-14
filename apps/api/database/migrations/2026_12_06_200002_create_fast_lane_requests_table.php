<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fast lane moves from the account (users.fast_lane, operator toggle) to the
 * sending domain (domains.fast_lane_at), granted on a customer's request
 * (fast_lane_requests) or by an operator. Accounts that had it keep it on
 * every domain they already verified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('fast_lane_at')->nullable();
        });

        Schema::create('fast_lane_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            // pending | approved | rejected | revoked | withdrawn
            $table->string('status', 20)->default('pending');
            // transactional | notifications | marketing | other
            $table->string('use_case', 20);
            $table->text('use_case_detail');
            $table->unsignedInteger('daily_volume');
            $table->unsignedInteger('peak_per_hour');
            $table->text('list_source');
            $table->text('unsubscribe');
            $table->string('website_url', 500);
            $table->string('sample_subject', 255);
            $table->text('sample_body');
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['domain_id', 'status']);
        });

        if (Schema::hasColumn('users', 'fast_lane')) {
            DB::table('domains')
                ->whereIn('user_id', DB::table('users')->where('fast_lane', true)->select('id'))
                ->where('verification_status', 'verified')
                ->whereNull('deleted_at')
                ->update(['fast_lane_at' => now()]);

            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('fast_lane');
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('fast_lane')->default(false);
        });
        DB::table('users')
            ->whereIn('id', DB::table('domains')->whereNotNull('fast_lane_at')->select('user_id'))
            ->update(['fast_lane' => true]);

        Schema::dropIfExists('fast_lane_requests');
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('fast_lane_at');
        });
    }
};
