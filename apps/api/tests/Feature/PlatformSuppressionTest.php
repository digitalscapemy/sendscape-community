<?php

namespace Tests\Feature;

use App\Mail\WelcomeEmail;
use App\Models\Suppression;
use App\Models\User;
use App\Services\PlatformMailer;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * user_id-null suppressions are the PLATFORM list (our own mail bounced or
 * was reported). They gate Sendscape's mail only - never a customer's send.
 */
class PlatformSuppressionTest extends TestCase
{
    use RefreshDatabase;

    protected $ses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ses = new class extends SesClient
        {
            public array $unsuppressed = [];

            public function __construct() {}

            public function unsuppress(string $address, ?string $tenantName = null): bool
            {
                $this->unsuppressed[] = [$address, $tenantName];

                return true;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);
    }

    public function test_a_platform_row_never_blocks_a_customer_but_their_own_row_does(): void
    {
        $customer = User::factory()->create();
        Suppression::create(['user_id' => null, 'address' => 'Shared@Gmail.com', 'reason' => 'complaint']);

        $this->assertFalse(Suppression::isSuppressedFor($customer, 'shared@gmail.com'));

        $customer->suppressions()->create(['address' => 'shared@gmail.com', 'reason' => 'bounce']);
        $this->assertTrue(Suppression::isSuppressedFor($customer, 'SHARED@gmail.com'));
    }

    public function test_platform_mail_skips_a_platform_suppressed_address(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'reported@gmail.com']);
        Suppression::create(['user_id' => null, 'address' => 'reported@gmail.com', 'reason' => 'complaint']);

        $this->assertFalse(app(PlatformMailer::class)->send($user, 'account.welcome', new WelcomeEmail($user)));
        Mail::assertNothingQueued();

        // A CUSTOMER's suppression of the same address is not ours to honour.
        Suppression::query()->update(['user_id' => User::factory()->create()->id]);
        $this->assertTrue(app(PlatformMailer::class)->send($user, 'account.welcome', new WelcomeEmail($user)));
    }

    public function test_superadmin_lists_and_lifts_only_platform_rows(): void
    {
        $customer = User::factory()->create();
        $own = $customer->suppressions()->create(['address' => 'mine@gmail.com', 'reason' => 'bounce']);
        $platform = Suppression::create(['user_id' => null, 'address' => 'ours@gmail.com', 'reason' => 'bounce']);

        Sanctum::actingAs($customer);
        $this->getJson('/api/superadmin/suppressions')->assertStatus(403);

        Sanctum::actingAs(User::factory()->superadmin()->create());
        $this->getJson('/api/superadmin/suppressions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.address', 'ours@gmail.com');

        $this->deleteJson("/api/superadmin/suppressions/{$own->id}")->assertStatus(404);
        $this->deleteJson("/api/superadmin/suppressions/{$platform->id}")->assertOk()->assertJsonPath('data.ses_cleared', true);

        $this->assertDatabaseMissing('suppressions', ['id' => $platform->id]);
        $this->assertDatabaseHas('suppressions', ['id' => $own->id]);
        $this->assertSame([['ours@gmail.com', null]], $this->ses->unsuppressed, 'the account-level SES list');
        $this->assertDatabaseHas('security_events', ['event' => 'admin.platform_suppression_removed']);
    }
}
