<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Custom MAIL FROM domain (Return-Path branding): registering send.<domain>
 * with SES, exposing the MX + SPF TXT records, and tracking the SES
 * MailFromDomainStatus - including the lazy backfill for legacy rows.
 */
class DomainMailFromTest extends TestCase
{
    use RefreshDatabase;

    public array $sesCalls = [];

    /** What the fake getIdentity returns for mail-from; tests override per case. */
    public ?string $sesMailFromDomain = null;

    public ?string $sesMailFromStatus = null;

    public bool $failMailFromPut = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sesCalls = [];
        $this->app->instance(SesClient::class, $this->fakeSes());
    }

    protected function fakeSes(): SesClient
    {
        $test = $this;

        return new class($test) extends SesClient
        {
            public function __construct(protected $test) {}

            public function createDomainIdentity(string $domain): array
            {
                $this->test->sesCalls[] = ['create', $domain];

                return ['tokens' => ['t1', 't2', 't3'], 'status' => 'PENDING'];
            }

            public function setMailFromDomain(string $domain, string $mailFromDomain): void
            {
                if ($this->test->failMailFromPut) {
                    throw new \RuntimeException('SES unavailable');
                }

                $this->test->sesCalls[] = ['mail_from', $domain, $mailFromDomain];
            }

            public function getIdentity(string $domain): array
            {
                return [
                    'verified' => true,
                    'dkim_status' => 'SUCCESS',
                    'tokens' => ['t1', 't2', 't3'],
                    'mail_from_domain' => $this->test->sesMailFromDomain,
                    'mail_from_status' => $this->test->sesMailFromStatus,
                ];
            }

            public function deleteEmailIdentity(string $domain): void
            {
                $this->test->sesCalls[] = ['delete', $domain];
            }
        };
    }

    protected function mailFromCalls(): array
    {
        return array_values(array_filter($this->sesCalls, fn ($c) => $c[0] === 'mail_from'));
    }

    public function test_store_registers_mail_from_and_exposes_mx_and_spf_records(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();

        $this->assertContains(['mail_from', 'kites.my', 'send.kites.my'], $this->sesCalls);

        $data = $response->json('data');
        $this->assertSame('send.kites.my', $data['mail_from_domain']);
        $this->assertSame('pending', $data['mail_from_status']);

        $records = collect($data['dns_records']);
        $this->assertCount(5, $records); // 3 DKIM CNAMEs + MX + TXT

        $mx = $records->firstWhere('type', 'MX');
        $this->assertSame('send.kites.my', $mx['name']);
        $this->assertSame('feedback-smtp.'.config('services.ses.region').'.amazonses.com', $mx['value']);
        $this->assertSame(10, $mx['priority']);

        $txt = $records->firstWhere('type', 'TXT');
        $this->assertSame('send.kites.my', $txt['name']);
        $this->assertSame('v=spf1 include:amazonses.com ~all', $txt['value']);
    }

    public function test_store_survives_a_mail_from_put_failure(): void
    {
        $this->failMailFromPut = true;
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/domains', ['accept_policy' => true, 'domain' => 'kites.my'])->assertCreated();
    }

    public function test_verify_survives_a_mail_from_put_failure(): void
    {
        // The exact prod incident of 2026-07-21: IAM denied the put and the
        // status check itself 500ed. It must degrade to a normal verify.
        $this->failMailFromPut = true;

        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'verification_status' => 'pending',
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.mail_from_status', 'pending');
    }

    public function test_poll_survives_a_mail_from_put_failure(): void
    {
        $this->failMailFromPut = true;

        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'verification_status' => 'pending',
        ]);

        $this->artisan('domains:poll')->assertSuccessful();

        // Verification still progressed despite the failed put.
        $this->assertSame('verified', $domain->fresh()->verification_status);
    }

    public function test_verify_records_mail_from_success_without_reput(): void
    {
        $this->sesMailFromDomain = 'send.mine.com';
        $this->sesMailFromStatus = 'SUCCESS';

        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'mail_from_domain' => 'send.mine.com',
            'verification_status' => 'pending',
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.mail_from_status', 'success');

        $this->assertSame([], $this->mailFromCalls());
        $this->assertSame('success', $domain->fresh()->mail_from_status);
    }

    public function test_verify_backfills_a_legacy_domain_without_mail_from(): void
    {
        // SES has no MAIL FROM configured and the row predates the column.
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'verification_status' => 'verified',
            'sending_enabled' => true,
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk();

        $this->assertSame([['mail_from', 'mine.com', 'send.mine.com']], $this->mailFromCalls());
        $domain->refresh();
        $this->assertSame('send.mine.com', $domain->mail_from_domain);
        $this->assertSame('pending', $domain->mail_from_status);
    }

    public function test_verify_reinitiates_after_failed(): void
    {
        // SES gives up after FAILED and never retries on its own; a manual
        // check must re-put to restart the MX lookup.
        $this->sesMailFromDomain = 'send.mine.com';
        $this->sesMailFromStatus = 'FAILED';

        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'mail_from_domain' => 'send.mine.com',
            'verification_status' => 'verified',
            'mail_from_status' => 'failed',
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/domains/{$domain->id}/verify")->assertOk();

        $this->assertSame([['mail_from', 'mine.com', 'send.mine.com']], $this->mailFromCalls());
        $this->assertSame('pending', $domain->fresh()->mail_from_status);
    }

    public function test_poll_picks_up_verified_domains_with_pending_mail_from(): void
    {
        // The backfill path: verified long ago, mail_from_status defaulted to
        // pending by the migration. Poll must select it despite verification
        // being done, register MAIL FROM, then record success on a later run.
        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'verification_status' => 'verified',
            'sending_enabled' => true,
            'mail_from_status' => 'pending',
        ]);

        $this->artisan('domains:poll')->assertSuccessful();
        $this->assertSame([['mail_from', 'mine.com', 'send.mine.com']], $this->mailFromCalls());
        $this->assertSame('pending', $domain->fresh()->mail_from_status);

        // Next run: SES now reports the configured domain with SUCCESS.
        $this->sesMailFromDomain = 'send.mine.com';
        $this->sesMailFromStatus = 'SUCCESS';

        $this->artisan('domains:poll')->assertSuccessful();
        $this->assertSame('success', $domain->fresh()->mail_from_status);
    }

    public function test_poll_does_not_reput_on_terminal_failure(): void
    {
        $this->sesMailFromDomain = 'send.mine.com';
        $this->sesMailFromStatus = 'FAILED';

        $user = User::factory()->create();
        $domain = Domain::create([
            'user_id' => $user->id,
            'domain' => 'mine.com',
            'mail_from_domain' => 'send.mine.com',
            'verification_status' => 'verified',
            'sending_enabled' => true,
            'mail_from_status' => 'temporary_failure',
        ]);

        $this->artisan('domains:poll')->assertSuccessful();

        // The cron records the failure but leaves re-initiation to the
        // dashboard's manual check, so failures stay visible.
        $this->assertSame([], $this->mailFromCalls());
        $this->assertSame('failed', $domain->fresh()->mail_from_status);
    }
}
