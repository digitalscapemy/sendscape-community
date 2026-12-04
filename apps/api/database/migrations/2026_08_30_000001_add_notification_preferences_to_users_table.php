<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Category-level email preferences, as booleans on users - the same shape
     * as allow_email_overage and auto_renew. Deliberately NOT a JSON column:
     * the newsletter audience is a plain indexed WHERE, which whereJsonContains
     * could not be, and a JSON predicate diverges between SQLite and Postgres.
     *
     * There are four categories but only three columns. Security alerts are
     * never suppressible (the GitHub/Stripe/AWS convention), and a column that
     * can never be false would be a lie in the schema - the UI renders that
     * row locked instead.
     *
     * Exit ramp if per-event granularity is ever needed: add a nullable
     * notification_overrides JSON column holding ONLY deviations from the
     * category default. Purely additive, no rewrite of the catalog.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('notify_operational')->default(true)->after('allow_email_overage');
            $table->boolean('notify_usage_digest')->default(true)->after('notify_operational');

            // Explicit opt-in (PDPA 2024 + CAN-SPAM). Never defaults true, and
            // never becomes true except through an audited user action.
            $table->boolean('notify_product_news')->default(false)->after('notify_usage_digest');

            // PDPA requires demonstrable consent - the boolean alone is not it.
            $table->timestamp('newsletter_consent_at')->nullable();
            $table->string('newsletter_consent_ip', 45)->nullable();
            $table->timestamp('newsletter_unsubscribed_at')->nullable();

            // Platform one-click unsubscribe. Deliberately a DIFFERENT column,
            // route and controller from contacts.unsubscribe_token - a
            // Sendscape user is not a marketing contact, and the two
            // unsubscribe surfaces must never touch each other's state.
            // Prefixed so a leaked token is self-identifying in logs.
            $table->string('newsletter_unsubscribe_token', 64)->nullable()->unique();
        });

        // Backfill here rather than in a separate artisan command, which is one
        // more thing to forget on deploy. saveQuietly: no observers, no events.
        User::query()
            ->whereNull('newsletter_unsubscribe_token')
            ->chunkById(500, function ($users) {
                foreach ($users as $user) {
                    $user->forceFill([
                        'newsletter_unsubscribe_token' => 'usr_'.Str::random(40),
                    ])->saveQuietly();
                }
            });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'notify_operational',
                'notify_usage_digest',
                'notify_product_news',
                'newsletter_consent_at',
                'newsletter_consent_ip',
                'newsletter_unsubscribed_at',
                'newsletter_unsubscribe_token',
            ]);
        });
    }
};
