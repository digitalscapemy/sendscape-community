<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SendCore;
use App\Support\AccountTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What customers read must carry neither the mail provider's internals nor
 * the platform's own timezone: timestamps follow the account's zone, and old
 * leaked provider error text is rewritten by the scrub migration.
 */
class CustomerDataHygieneTest extends TestCase
{
    use RefreshDatabase;

    protected function log(User $user, array $attrs = []): SendLog
    {
        return SendLog::create(array_merge([
            'user_id' => $user->id,
            'from_address' => 'hi@example.com',
            'to_address' => 'a@dest.com',
            'subject' => 'Hi',
            'status' => 'accepted',
        ], $attrs));
    }

    public function test_public_timestamps_use_the_account_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00', config('app.timezone')));
        $user = User::factory()->create();
        $user->forceFill(['timezone' => 'America/New_York'])->save();

        $email = $this->log($user)->fresh()->presentPublic();
        $suppression = Suppression::create(['user_id' => $user->id, 'address' => 'x@dest.com', 'reason' => 'manual'])->presentPublic();

        // 10:00 in the platform zone (UTC+8) is 21:00 the day before in New York (UTC-5).
        $this->assertSame('2026-01-14T21:00:00-05:00', $email['created_at']);
        $this->assertSame('2026-01-14T21:00:00-05:00', $email['last_event_at']);
        $this->assertSame('2026-01-14T21:00:00-05:00', $suppression['created_at']);
    }

    public function test_an_unknown_zone_falls_back_to_utc_and_a_change_is_picked_up(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00', config('app.timezone')));
        $user = User::factory()->create();
        $user->forceFill(['timezone' => 'Mars/Olympus'])->save();
        $log = $this->log($user);

        $this->assertSame('2026-01-15T02:00:00+00:00', $log->fresh()->presentPublic()['created_at']);

        $user->forceFill(['timezone' => 'Europe/London'])->save();
        AccountTime::forget($user->id);

        $this->assertSame('2026-01-15T02:00:00+00:00', $log->fresh()->presentPublic()['created_at']);

        $user->forceFill(['timezone' => 'Asia/Tokyo'])->save();
        AccountTime::forget($user->id);

        $this->assertSame('2026-01-15T11:00:00+09:00', $log->fresh()->presentPublic()['created_at']);
    }

    public function test_an_untouched_default_zone_follows_the_signup_country(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00', config('app.timezone')));

        $us = User::factory()->create();
        $us->forceFill(['timezone' => AccountTime::PLATFORM_DEFAULT, 'signup_country' => 'US'])->save();
        $my = User::factory()->create();
        $my->forceFill(['timezone' => AccountTime::PLATFORM_DEFAULT, 'signup_country' => 'MY'])->save();
        $chosen = User::factory()->create();
        $chosen->forceFill(['timezone' => 'Asia/Tokyo', 'signup_country' => 'US'])->save();

        $this->assertSame('2026-01-14T21:00:00-05:00', $this->log($us)->fresh()->presentPublic()['created_at']);
        $this->assertSame('2026-01-15T10:00:00+08:00', $this->log($my)->fresh()->presentPublic()['created_at']);
        // A zone the person actually picked beats the country guess.
        $this->assertSame('2026-01-15T11:00:00+09:00', $this->log($chosen)->fresh()->presentPublic()['created_at']);
        $this->assertSame('Europe/Lisbon', AccountTime::forCountry('pt'));
        $this->assertNull(AccountTime::forCountry('XX1'));
    }

    public function test_data_no_track_maps_to_the_provider_attribute_only_on_links(): void
    {
        $this->assertSame('<a href="https://x.test" ses:no-track>x</a>', SendCore::providerHtml('<a href="https://x.test" data-no-track>x</a>'));
        $this->assertSame('<a ses:no-track href="https://x.test">x</a>', SendCore::providerHtml('<a data-no-track="true" href="https://x.test">x</a>'));
        // The provider's own form keeps working; other tags are untouched.
        $this->assertSame('<a ses:no-track href="#">x</a>', SendCore::providerHtml('<a ses:no-track href="#">x</a>'));
        $this->assertSame('<p data-no-track>x</p>', SendCore::providerHtml('<p data-no-track>x</p>'));
        $this->assertNull(SendCore::providerHtml(null));
    }

    public function test_the_scrub_migration_rewrites_leaked_provider_text(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['is_paused' => true, 'paused_reason' => "SES paused this account's sending tenant for reputation."])->save();

        $raw = $this->log($user, ['status' => 'failed', 'error' => 'Error executing "SendEmail" on "https://email.ap-southeast-1.amazonaws.com"; User: arn:aws:iam::123456789012:user/x is not authorized']);
        $rejected = $this->log($user, ['status' => 'failed', 'error' => 'ses_rejected: Bad content']);
        $paused = $this->log($user, ['status' => 'rejected', 'error' => 'tenant_paused: SES paused this tenant for reputation.']);
        $ours = $this->log($user, ['status' => 'rejected', 'error' => 'recipient_suppressed: The recipient is on your suppression list.']);

        (require database_path('migrations/2026_10_29_000001_scrub_provider_details_from_customer_data.php'))->up();

        $this->assertSame(SendCore::PROVIDER_ERROR_LOG, $raw->fresh()->error);
        $this->assertSame('content_rejected: Bad content', $rejected->fresh()->error);
        $this->assertSame(SendCore::TENANT_PAUSED_LOG, $paused->fresh()->error);
        $this->assertSame('recipient_suppressed: The recipient is on your suppression list.', $ours->fresh()->error);
        $this->assertSame(SendCore::TENANT_PAUSED_REASON, $user->fresh()->paused_reason);

        $this->assertSame(0, DB::table('send_logs')->where('error', 'like', '%amazonaws%')->orWhere('error', 'like', '%SES%')->count());
    }
}
