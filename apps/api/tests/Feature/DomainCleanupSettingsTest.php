<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\DomainLifecycle;
use App\Services\SuspendedDomainRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Superadmin > Domain cleanup: the periods live in the settings store, not
 * env, and every reader (observer, both sweeps, health) follows them.
 */
class DomainCleanupSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_superadmin' => true])->save();

        return $admin;
    }

    public function test_defaults_are_14_days_unverified_and_7_days_suspended(): void
    {
        $this->assertSame(14, DomainLifecycle::unverifiedTtlDays());
        $this->assertSame(3, DomainLifecycle::unverifiedWarningDays());
        $this->assertSame(7, DomainLifecycle::suspendedReleaseDays());

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/superadmin/domain-cleanup')->assertOk()
            ->assertJsonPath('data.settings.unverified_ttl_days', 14)
            ->assertJsonPath('data.settings.suspended_release_days', 7)
            ->assertJsonPath('data.defaults.unverified_ttl_days', 14);
    }

    public function test_saved_periods_drive_new_deadlines_and_the_health_release_date(): void
    {
        Sanctum::actingAs($this->admin());
        $this->patchJson('/api/superadmin/domain-cleanup', [
            'unverified_ttl_days' => 10,
            'unverified_warning_days' => 2,
            'suspended_release_days' => 5,
        ])->assertOk()->assertJsonPath('data.settings.unverified_ttl_days', 10);

        $owner = User::factory()->create();
        $domain = Domain::create(['user_id' => $owner->id, 'domain' => 'new.test', 'verification_status' => 'pending']);
        $this->assertEqualsWithDelta(now()->addDays(10)->timestamp, $domain->auto_delete_at->timestamp, 5);

        $owner->forceFill(['suspended_at' => now()->subDay(), 'suspended_reason' => 'x'])->save();
        $status = SuspendedDomainRelease::status($owner->fresh());
        $this->assertSame(5, $status['days']);

        $this->assertDatabaseHas('security_events', ['event' => 'admin.domain_cleanup_updated']);
    }

    public function test_reset_returns_to_the_default(): void
    {
        Sanctum::actingAs($this->admin());
        $this->patchJson('/api/superadmin/domain-cleanup', ['suspended_release_days' => 20])->assertOk();
        $this->patchJson('/api/superadmin/domain-cleanup', ['reset' => ['suspended_release_days']])
            ->assertOk()->assertJsonPath('data.settings.suspended_release_days', 7);
    }

    public function test_the_warning_must_come_before_removal_and_bounds_hold(): void
    {
        Sanctum::actingAs($this->admin());
        $this->patchJson('/api/superadmin/domain-cleanup', ['unverified_ttl_days' => 3, 'unverified_warning_days' => 3])
            ->assertStatus(422)->assertJsonValidationErrors('unverified_warning_days');
        $this->patchJson('/api/superadmin/domain-cleanup', ['suspended_release_days' => 500])
            ->assertStatus(422)->assertJsonValidationErrors('suspended_release_days');

        $this->assertSame(14, DomainLifecycle::unverifiedTtlDays());
    }

    public function test_zero_switches_the_sweeps_off(): void
    {
        Sanctum::actingAs($this->admin());
        $this->patchJson('/api/superadmin/domain-cleanup', ['unverified_ttl_days' => 0, 'suspended_release_days' => 0])->assertOk();

        $this->artisan('domains:prune-unverified')->expectsOutputToContain('Auto-removal is off')->assertSuccessful();
        $this->artisan('domains:release-suspended')->expectsOutputToContain('Release is off')->assertSuccessful();
    }

    public function test_customers_cannot_read_or_change_it(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/superadmin/domain-cleanup')->assertForbidden();
        $this->patchJson('/api/superadmin/domain-cleanup', ['unverified_ttl_days' => 1])->assertForbidden();
    }
}
