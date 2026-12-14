<?php

namespace Tests\Feature;

use App\Mail\AccountResumed;
use App\Models\NotificationSend;
use App\Models\User;
use App\Services\PlatformMailer;
use App\Support\NotificationCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Tests\TestCase;

class PlatformMailerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function mailer(): PlatformMailer
    {
        return app(PlatformMailer::class);
    }

    public function test_a_suppressible_event_respects_the_preference(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['notify_operational' => false])->save();

        $sent = $this->mailer()->send($user, 'domain.verified', new AccountResumed($user));

        $this->assertFalse($sent);
        Mail::assertNothingQueued();
    }

    public function test_a_suppressible_event_is_queued_when_the_preference_is_on(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($user->notify_operational);
        $this->assertTrue($this->mailer()->send($user, 'domain.verified', new AccountResumed($user)));

        Mail::assertQueued(AccountResumed::class, 1);
    }

    /**
     * Billing, legal and security mail is not a preference. This is the test
     * that stops someone "tidying up" the always flag out of the catalog.
     */
    public function test_unconditional_mail_ignores_every_preference(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'notify_operational' => false,
            'notify_usage_digest' => false,
            'notify_product_news' => false,
        ])->save();

        $always = [
            'account.paused',
            'account.resumed',
            'account.welcome',
            'security.password_changed',
            'security.new_device_signin',
            'security.api_key_created',
            'security.api_key_revoked',
            'security.smtp_credential_created',
        ];

        foreach ($always as $event) {
            $this->assertTrue(
                $this->mailer()->send($user, $event, new AccountResumed($user)),
                "[{$event}] must ignore preferences."
            );
        }

        Mail::assertQueued(AccountResumed::class, count($always));
    }

    public function test_a_purged_tombstone_is_never_mailed_even_for_always_events(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['purged_at' => now()])->save();

        $this->assertFalse($this->mailer()->send($user, 'account.paused', new AccountResumed($user)));

        Mail::assertNothingQueued();
    }

    public function test_the_dedupe_key_makes_a_send_once_only(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($this->mailer()->send($user, 'domain.verified', new AccountResumed($user), 'domain:1'));
        $this->assertFalse($this->mailer()->send($user, 'domain.verified', new AccountResumed($user), 'domain:1'));

        Mail::assertQueued(AccountResumed::class, 1);
        $this->assertSame(1, NotificationSend::where('user_id', $user->id)->count());
    }

    public function test_a_different_dedupe_key_is_a_different_send(): void
    {
        $user = User::factory()->create();

        $this->mailer()->send($user, 'domain.verified', new AccountResumed($user), 'domain:1');
        $this->mailer()->send($user, 'domain.verified', new AccountResumed($user), 'domain:2');

        Mail::assertQueued(AccountResumed::class, 2);
        $this->assertSame(2, NotificationSend::where('user_id', $user->id)->count());
    }

    public function test_an_unknown_event_key_throws(): void
    {
        $user = User::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        $this->mailer()->send($user, 'not.a.real.event', new AccountResumed($user));
    }

    /**
     * Event keys contain dots, and config()/Arr::get() read a dot as nesting -
     * so looking one up through them resolves to null and silently disables
     * every platform email. Each caller wraps its send in try/catch, so the
     * failure would be invisible. This walks the whole catalog.
     */
    public function test_every_catalogued_event_actually_resolves(): void
    {
        $keys = NotificationCatalog::keys();

        $this->assertNotEmpty($keys);

        foreach ($keys as $key) {
            $event = NotificationCatalog::get($key);

            $this->assertContains(
                $event['category'],
                ['operational', 'security', 'product_news', 'usage_digest', 'policy_updates'],
                "[{$key}] has an unknown category."
            );
            $this->assertIsBool($event['always'], "[{$key}] has a non-boolean always flag.");
        }
    }

    public function test_security_is_never_a_toggleable_category(): void
    {
        $this->assertNotContains('security', NotificationCatalog::toggleableCategories());

        $user = User::factory()->create();
        $user->forceFill(['notify_operational' => false])->save();

        // Security has no column at all, so it can never be switched off.
        $this->assertTrue($user->wantsNotification('security.password_changed'));
    }

    /**
     * The actual enforcement of "no caller can bypass the preference check".
     * PlatformMailer is the only place in app/ allowed to touch the facade.
     */
    public function test_platform_mailer_is_the_only_caller_of_the_mail_facade(): void
    {
        $offenders = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace(DIRECTORY_SEPARATOR, '/', $file->getPathname());

            if (str_ends_with($path, 'Services/PlatformMailer.php')) {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), 'Mail::to(')) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'Platform mail must go through PlatformMailer.');
    }
}
