<?php

namespace Tests\Feature;

use App\Models\QuotaCounter;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The daily quota resets at midnight in the account's quota timezone -
 * captured at signup, chosen once in a required popup otherwise, and locked:
 * only an operator can move it, and a move never refills today's quota.
 */
class QuotaTimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function register(array $overrides = []): User
    {
        $this->postJson('/api/auth/register', $overrides + ['accept_terms' => true,
            'name' => 'Ali Bakar',
            'email' => 'ali@example.com',
            'password' => 'password1234',
        ])->assertCreated();

        return User::where('email', 'ali@example.com')->sole();
    }

    public function test_signup_locks_the_browser_zone_as_the_quota_zone_only(): void
    {
        $user = $this->register(['timezone' => 'Europe/London']);

        $this->assertSame('Europe/London', $user->quota_timezone);
        // The country follows from the zone.
        $this->assertSame('GB', $user->country);
        // The display preference is not reachable from the register payload.
        $this->assertSame('Asia/Kuala_Lumpur', $user->timezone);
    }

    public function test_an_unknown_or_missing_zone_never_fails_signup(): void
    {
        $user = $this->register(['timezone' => 'Mars/Olympus']);

        $this->assertNull($user->quota_timezone);
        $this->assertNull($user->country);
        // Display zone keeps its default.
        $this->assertSame('Asia/Kuala_Lumpur', $user->timezone);
    }

    public function test_the_day_key_follows_the_quota_zone(): void
    {
        // 02:00 MYT on the 20th = 18:00 UTC on the 19th = 14:00 New York on the 19th.
        $this->travelTo(Carbon::create(2026, 3, 20, 2, 0, 0, 'Asia/Kuala_Lumpur'));
        $user = User::factory()->create();

        $this->assertSame('2026-03-20', QuotaCounter::dayKey(null, $user));

        $user->forceFill(['quota_timezone' => 'America/New_York'])->save();
        $this->assertSame('2026-03-19', QuotaCounter::dayKey(null, $user));
        // Platform-wide "today" stays on the app zone.
        $this->assertSame('2026-03-20', QuotaCounter::dayKey());

        QuotaCounter::incrementFor($user);
        $this->assertSame(1, QuotaCounter::currentDayCount($user));
        $this->assertSame(1, QuotaCounter::where('period', 'day')->where('period_key', '2026-03-19')->value('count'));
    }

    public function test_the_zone_is_set_once_by_the_customer(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/auth/me')->assertJsonPath('data.quota_timezone', null);

        $this->postJson('/api/settings/quota-timezone', ['country' => 'ID', 'timezone' => 'Nope/Zone'])->assertJsonValidationErrors('timezone');
        $this->postJson('/api/settings/quota-timezone', ['timezone' => 'Asia/Jakarta'])->assertJsonValidationErrors('country');
        $this->postJson('/api/settings/quota-timezone', ['country' => 'XX', 'timezone' => 'Asia/Jakarta'])->assertJsonValidationErrors('country');
        // The zone must belong to the confirmed country.
        $this->postJson('/api/settings/quota-timezone', ['country' => 'MY', 'timezone' => 'Asia/Jakarta'])->assertJsonValidationErrors('timezone');
        $this->assertNull($user->fresh()->quota_timezone);

        // A multi-zone country: any of its own zones.
        $this->postJson('/api/settings/quota-timezone', ['country' => 'ID', 'timezone' => 'Asia/Makassar'])
            ->assertOk()
            ->assertJsonPath('data.quota_timezone', 'Asia/Makassar')
            ->assertJsonPath('data.country', 'ID');

        $this->postJson('/api/settings/quota-timezone', ['country' => 'KI', 'timezone' => 'Pacific/Kiritimati'])
            ->assertStatus(409)
            ->assertJsonPath('error', 'quota_timezone_locked');

        $this->assertSame('Asia/Makassar', $user->fresh()->quota_timezone);
        $this->assertSame(1, SecurityEvent::where('event', 'quota_timezone.set')->count());
    }

    public function test_choosing_a_zone_never_refills_todays_quota(): void
    {
        // 02:00 MYT on the 20th: in New York it is still the 19th - a fresh key.
        $this->travelTo(Carbon::create(2026, 3, 20, 2, 0, 0, 'Asia/Kuala_Lumpur'));
        $user = User::factory()->create();
        foreach (range(1, 7) as $_) {
            QuotaCounter::incrementFor($user);
        }
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/quota-timezone', ['country' => 'US', 'timezone' => 'America/New_York'])->assertOk();

        $this->assertSame(7, QuotaCounter::currentDayCount($user->fresh()));
    }

    public function test_only_an_operator_can_move_it_and_the_customer_sees_it(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['quota_timezone' => 'Asia/Jakarta'])->save();
        QuotaCounter::incrementFor($user);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->patchJson("/api/superadmin/users/{$user->id}", ['quota_timezone' => 'Bad/Zone'])->assertJsonValidationErrors('quota_timezone');
        $this->patchJson("/api/superadmin/users/{$user->id}", ['quota_timezone' => 'Pacific/Auckland'])
            ->assertOk()
            ->assertJsonPath('data.quota_timezone', 'Pacific/Auckland');

        $user->refresh();
        $this->assertSame('Pacific/Auckland', $user->quota_timezone);
        // An operator move re-derives the country from the zone.
        $this->assertSame('NZ', $user->country);
        $this->assertSame(1, QuotaCounter::currentDayCount($user));

        $event = SecurityEvent::where('event', 'admin.quota_timezone_changed')->sole();
        $this->assertSame(['from' => 'Asia/Jakarta', 'to' => 'Pacific/Auckland'], $event->meta);

        Sanctum::actingAs($user);
        $events = collect($this->getJson('/api/settings/security-events')->assertOk()->json('data'));
        $this->assertTrue($events->contains(fn ($e) => ($e['event'] ?? null) === 'admin.quota_timezone_changed'));
    }

    public function test_countries_list_their_zones_and_suggest_the_browsers_country(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $res = $this->getJson('/api/settings/countries?zone=Asia/Jakarta')->assertOk()->assertJsonPath('suggested', 'ID');
        $countries = collect($res->json('data'))->keyBy('code');

        // One zone: nothing more to choose.
        $this->assertSame(['Asia/Kuala_Lumpur', 'Asia/Kuching'], array_column($countries['MY']['zones'], 'id'));
        $this->assertSame('Asia/Kuala_Lumpur', $countries['MY']['default']);
        $this->assertSame(['Asia/Singapore'], array_column($countries['SG']['zones'], 'id'));
        // Several: the main one is the default.
        $this->assertSame('Asia/Jakarta', $countries['ID']['default']);
        $this->assertContains('Asia/Jayapura', array_column($countries['ID']['zones'], 'id'));
        $this->assertSame('America/New_York', $countries['US']['default']);

        $this->getJson('/api/settings/countries?zone=Nope')->assertJsonPath('suggested', null);
    }

    public function test_the_superadmin_list_counts_today_in_each_accounts_zone(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 20, 2, 0, 0, 'Asia/Kuala_Lumpur'));
        $ny = User::factory()->create(['email' => 'ny@example.com']);
        $ny->forceFill(['quota_timezone' => 'America/New_York'])->save();
        QuotaCounter::incrementFor($ny);
        QuotaCounter::incrementFor($ny);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $row = collect($this->getJson('/api/superadmin/users?search=ny@example.com')->assertOk()->json('data'))->sole();

        $this->assertSame(2, $row['sends_today']);
    }
}
