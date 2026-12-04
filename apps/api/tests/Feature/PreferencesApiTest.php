<?php

namespace Tests\Feature;

use App\Models\QuotaCounter;
use App\Models\User;
use App\Support\Timezones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PreferencesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_endpoints_require_authentication(): void
    {
        $this->getJson('/api/settings/timezones')->assertUnauthorized();
        $this->patchJson('/api/settings/preferences', [
            'timezone' => 'UTC',
            'time_format' => '24',
        ])->assertUnauthorized();
    }

    /**
     * SQLite rebuilds the table on ALTER and has dropped column defaults
     * before, which is why User::$attributes restates them.
     */
    public function test_defaults_are_malaysian_time_and_a_twelve_hour_clock(): void
    {
        $user = User::factory()->create();

        $this->assertSame('Asia/Kuala_Lumpur', $user->timezone);
        $this->assertSame('12', $user->time_format);
    }

    public function test_preferences_ride_along_on_the_auth_response(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.timezone', 'Asia/Kuala_Lumpur')
            ->assertJsonPath('data.time_format', '12');
    }

    public function test_a_user_can_change_their_zone_and_clock(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/settings/preferences', [
            'timezone' => 'Asia/Singapore',
            'time_format' => '24',
        ])
            ->assertOk()
            ->assertJsonPath('data.timezone', 'Asia/Singapore')
            ->assertJsonPath('data.time_format', '24');

        $user->refresh();

        $this->assertSame('Asia/Singapore', $user->timezone);
        $this->assertSame('24', $user->time_format);
    }

    public function test_an_unknown_zone_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach (['Mars/Phobos', '', '+08:00'] as $bad) {
            $this->patchJson('/api/settings/preferences', [
                'timezone' => $bad,
                'time_format' => '12',
            ])->assertStatus(422)->assertJsonValidationErrors('timezone');
        }
    }

    public function test_an_unknown_clock_format_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach (['24h', 'am', '0'] as $bad) {
            $this->patchJson('/api/settings/preferences', [
                'timezone' => 'UTC',
                'time_format' => $bad,
            ])->assertStatus(422)->assertJsonValidationErrors('time_format');
        }
    }

    /**
     * The picker and the validator must be built from the same list, or the
     * form can offer a value the API then refuses.
     */
    public function test_every_offered_option_is_accepted_by_the_validator(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $options = $this->getJson('/api/settings/timezones')->assertOk()->json('data');

        $this->assertNotEmpty($options);
        $this->assertContains('Asia/Kuala_Lumpur', array_column($options, 'id'));

        foreach (array_column($options, 'id') as $id) {
            $this->assertContains($id, Timezones::all());
        }
    }

    public function test_preferences_are_not_mass_assignable(): void
    {
        $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Mass Assign',
            'email' => 'masstz@example.com',
            'password' => 'password123',
            'timezone' => 'America/New_York',
            'time_format' => '24',
        ])->assertCreated();

        $user = User::where('email', 'masstz@example.com')->firstOrFail();

        $this->assertSame('Asia/Kuala_Lumpur', $user->timezone);
        $this->assertSame('12', $user->time_format);
    }

    public function test_the_profile_endpoint_ignores_preference_fields(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/settings/profile', [
            'name' => 'Renamed',
            'timezone' => 'America/New_York',
        ])->assertOk();

        $user->refresh();

        $this->assertSame('Renamed', $user->name);
        $this->assertSame('Asia/Kuala_Lumpur', $user->timezone);
    }

    /**
     * THE regression that matters.
     *
     * A user timezone is a rendering concern. If someone ever "fixes" quota to
     * be timezone-aware, every counter is re-keyed and monthly usage silently
     * resets or double-counts. Quota keys must be byte-identical no matter
     * what zone the user picked.
     */
    public function test_a_user_timezone_never_moves_a_quota_period(): void
    {
        $this->travelTo(Carbon::create(2026, 3, 20, 2, 0, 0));

        $user = User::factory()->create();
        $user->forceFill(['billing_anchor_at' => Carbon::create(2026, 1, 15, 9)])->save();

        $dayBefore = QuotaCounter::dayKey(null, $user->fresh());
        $monthBefore = QuotaCounter::monthKey($user->fresh());
        $resetsBefore = QuotaCounter::monthResetsOn($user->fresh())->toDateString();

        // 13 hours behind MYT: a naive implementation would report yesterday.
        $user->forceFill(['timezone' => 'America/New_York'])->save();

        // The DISPLAY zone never moves the daily key (that is quota_timezone,
        // a separate locked column - see QuotaTimezoneTest).
        $this->assertSame($dayBefore, QuotaCounter::dayKey(null, $user->fresh()));
        $this->assertSame($monthBefore, QuotaCounter::monthKey($user->fresh()));
        $this->assertSame($resetsBefore, QuotaCounter::monthResetsOn($user->fresh())->toDateString());
    }

    /** Display helpers are the ONLY place the preference may be read. */
    public function test_the_display_helper_renders_in_the_users_zone(): void
    {
        $user = User::factory()->create();
        $at = Carbon::create(2026, 3, 15, 1, 30, 0, 'Asia/Kuala_Lumpur');

        $this->assertSame('15/03/2026', $user->formatForUser($at));

        // 1:30am MYT on the 15th is still the 14th in New York.
        $user->forceFill(['timezone' => 'America/New_York'])->save();
        $this->assertSame('14/03/2026', $user->fresh()->formatForUser($at));
    }

    /**
     * The column is NOT NULL with a default, so null cannot arrive through a
     * normal path - the guard is against an empty value, and against a null
     * timestamp having no date to render.
     */
    public function test_the_display_helper_falls_back_to_the_app_timezone(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['timezone' => ''])->save();

        $this->assertSame(config('app.timezone'), $user->fresh()->displayTimezone());
        $this->assertSame('', $user->fresh()->formatForUser(null));
    }
}
