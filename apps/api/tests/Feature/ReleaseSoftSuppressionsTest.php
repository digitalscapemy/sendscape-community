<?php

namespace Tests\Feature;

use App\Console\Commands\ReleaseSoftSuppressions;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SesClient;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReleaseSoftSuppressionsTest extends TestCase
{
    use RefreshDatabase;

    protected $spy;

    protected $ses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spy = new class extends WebhookDispatcher
        {
            public array $events = [];

            public function emit(string $event, User $user, array $data, ?string $dedupe = null): void
            {
                $this->events[] = ['event' => $event, 'user' => $user->id, 'address' => $data['address'] ?? null];
            }
        };
        $this->app->instance(WebhookDispatcher::class, $this->spy);
        $this->ses = new class extends SesClient
        {
            public array $released = [];

            public function __construct() {}

            public array $refuse = [];

            public function unsuppress(string $address, ?string $tenantName = null): bool
            {
                if (in_array($address, $this->refuse, true)) {
                    return false;
                }
                $this->released[] = $address;

                return true;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);
    }

    public function test_pattern_matches_transient_diagnostics_only(): void
    {
        foreach ([
            'smtp; 554 4.4.7 Message expired: unable to deliver in 840 minutes.<452-4.2.2 The recipient\'s inbox is out of storage space.>',
            'smtp; 452 4.2.2 The email account that you tried to reach is over quota',
            'smtp; 421 Service not available',
        ] as $soft) {
            $this->assertTrue(ReleaseSoftSuppressions::isSoft($soft), $soft);
        }
        foreach ([
            'smtp; 550 5.1.1 The email account that you tried to reach does not exist',
            'Amazon SES did not send the message to this address because it is on the suppression list for your account.',
            'Amazon SES has suppressed sending to this address due to email validation.',
            'smtp; 552 1 Requested mail action aborted, mailbox not found',
            'smtp; 550-5.7.1 The user or domain that you are sending to has a policy',
            'Delivered to 4.4.7.8',
            null,
            '',
        ] as $hard) {
            $this->assertFalse(ReleaseSoftSuppressions::isSoft($hard), (string) $hard);
        }
    }

    public function test_dry_run_lists_without_deleting_and_apply_releases_only_soft_bounces(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $mk = fn (User $u, string $addr, string $reason, ?string $detail) => Suppression::create(['user_id' => $u->id, 'address' => $addr, 'reason' => $reason, 'detail' => $detail]);
        $mk($a, 'expired@gmail.com', 'bounce', 'smtp; 554 4.4.7 Message expired: unable to deliver in 840 minutes.<452-4.2.2 inbox is out of storage space>');
        $mk($a, 'full@gmail.com', 'bounce', 'smtp; 452 4.2.2 over quota');
        $mk($a, 'nouser@gmail.com', 'bounce', 'smtp; 550 5.1.1 user unknown');
        $mk($a, 'seslist@gmail.com', 'bounce', 'Amazon SES did not send the message to this address because it is on the suppression list for your account.');
        $mk($a, 'spam@gmail.com', 'complaint', 'abuse');
        $mk($a, 'manual@gmail.com', 'manual', null);
        $mk($b, 'other@gmail.com', 'bounce', 'smtp; 452 4.2.2 over quota');

        $this->artisan('suppressions:release-soft')
            ->expectsOutputToContain('3 soft-bounce suppression(s) would be released')
            ->assertExitCode(0);
        $this->assertSame(7, Suppression::count());
        $this->assertSame([], $this->ses->released);

        $this->artisan('suppressions:release-soft', ['--apply' => true, '--user' => $a->id, '--pace' => 0])
            ->expectsOutputToContain('Released 2')
            ->assertExitCode(0);

        $this->assertSame(5, Suppression::count());
        $this->assertDatabaseMissing('suppressions', ['address' => 'expired@gmail.com']);
        $this->assertDatabaseMissing('suppressions', ['address' => 'full@gmail.com']);
        $this->assertDatabaseHas('suppressions', ['address' => 'nouser@gmail.com']);
        $this->assertDatabaseHas('suppressions', ['address' => 'seslist@gmail.com']);
        $this->assertDatabaseHas('suppressions', ['address' => 'other@gmail.com']);
        $this->assertEqualsCanonicalizing(['expired@gmail.com', 'full@gmail.com'], $this->ses->released);
        $this->assertCount(2, array_filter($this->spy->events, fn ($e) => $e['event'] === 'suppression.deleted' && $e['user'] === $a->id));

        $this->artisan('suppressions:release-soft', ['--apply' => true, '--pace' => 0])->assertExitCode(0);
        $this->assertDatabaseMissing('suppressions', ['address' => 'other@gmail.com']);
        $this->assertSame(4, Suppression::count());
    }

    public function test_a_row_ses_refuses_to_release_is_kept_for_a_rerun(): void
    {
        $u = User::factory()->create();
        Suppression::create(['user_id' => $u->id, 'address' => 'stuck@gmail.com', 'reason' => 'bounce', 'detail' => 'smtp; 452 4.2.2 over quota']);
        Suppression::create(['user_id' => $u->id, 'address' => 'free@gmail.com', 'reason' => 'bounce', 'detail' => 'smtp; 452 4.2.2 over quota']);
        $this->ses->refuse = ['stuck@gmail.com'];

        $this->artisan('suppressions:release-soft', ['--apply' => true, '--pace' => 0])
            ->expectsOutputToContain('Released 1')
            ->expectsOutputToContain('Kept 1')
            ->assertExitCode(1);

        $this->assertDatabaseHas('suppressions', ['address' => 'stuck@gmail.com']);
        $this->assertDatabaseMissing('suppressions', ['address' => 'free@gmail.com']);
        $this->assertCount(1, array_filter($this->spy->events, fn ($e) => $e['event'] === 'suppression.deleted'));
    }

    public function test_ses_unsuppress_command_takes_addresses_and_a_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'addr');
        file_put_contents($file, "third@gmail.com\n\nnot-an-email\nFirst@gmail.com\n");
        $this->ses->refuse = ['second@gmail.com'];

        $this->artisan('ses:unsuppress', ['addresses' => ['first@gmail.com', 'second@gmail.com'], '--file' => $file, '--pace' => 0])
            ->expectsOutputToContain('2 of 3 removed')
            ->expectsOutputToContain('Re-run for: second@gmail.com')
            ->assertExitCode(1);

        $this->assertEqualsCanonicalizing(['first@gmail.com', 'third@gmail.com'], $this->ses->released);
        unlink($file);
    }
}
