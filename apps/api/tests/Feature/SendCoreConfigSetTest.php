<?php

namespace Tests\Feature;

use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The rule that keeps the configuration set from ever failing a send: it
 * rides along always without a TenantName, and with a TenantName only once
 * the tenant has it associated (users.ses_config_set). Empty config = off.
 */
class SendCoreConfigSetTest extends TestCase
{
    use RefreshDatabase;

    protected SesClient $fake;

    protected SendCore $core;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->fake = new class extends SesClient
        {
            public ?string $tenant = 'UNSET';

            public array $options = [];

            /** Every options array seen, in order. */
            public array $calls = [];

            /** Throw this AWS error code + message whenever options carry a configuration set. */
            public ?array $refuseSet = null;

            public ?string $rawTenant = 'UNSET';

            public array $rawOptions = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->tenant = $tenantName;
                $this->options = $options;
                $this->calls[] = $options;
                if ($this->refuseSet && isset($options['configuration_set'])) {
                    throw new AwsException($this->refuseSet[1], new Command('SendEmail'), ['code' => $this->refuseSet[0], 'message' => $this->refuseSet[1]]);
                }

                return 'fake-message-id';
            }

            public function sendRaw(string $rawMessage, array $recipients, ?string $tenantName = null, array $options = []): string
            {
                $this->rawTenant = $tenantName;
                $this->rawOptions = $options;

                return 'fake-raw-id';
            }
        };
        $this->core = new SendCore($this->fake);
    }

    protected function userWithDomain(array $domainAttrs = [], array $userAttrs = []): array
    {
        $user = User::factory()->create($userAttrs);
        $domain = Domain::create(array_merge([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ], $domainAttrs));

        return [$user, $domain];
    }

    protected function payload(array $over = []): array
    {
        return array_merge(['from' => 'hello@example.com', 'to' => ['user@dest.com'], 'subject' => 'Hi', 'text' => 'Hi'], $over);
    }

    public function test_feature_off_sends_no_configuration_keys(): void
    {
        config(['services.ses.configuration_set' => null]);
        [$user] = $this->userWithDomain(['track_opens' => true, 'track_clicks' => true]);

        $this->core->send($user, $this->payload());

        $this->assertArrayNotHasKey('configuration_set', $this->fake->options);
        $this->assertArrayNotHasKey('tracking', $this->fake->options);
    }

    public function test_without_a_tenant_the_set_and_the_domains_tracking_flags_always_ride_along(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        [$user] = $this->userWithDomain(['track_opens' => true]);

        $this->core->send($user, $this->payload());

        $this->assertNull($this->fake->tenant);
        $this->assertSame('sendscape-v1', $this->fake->options['configuration_set']);
        $this->assertSame(['opens' => true, 'clicks' => false], $this->fake->options['tracking']);
    }

    public function test_with_a_tenant_the_set_needs_the_association_stamp(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        [$user] = $this->userWithDomain(['ses_tenant_at' => now()]);
        $user->forceFill(['ses_tenant_at' => now()])->save();

        // Tenant sends, set NOT yet associated: TenantName alone (today's proven path).
        $this->core->send($user, $this->payload());
        $this->assertSame("user-{$user->id}", $this->fake->tenant);
        $this->assertArrayNotHasKey('configuration_set', $this->fake->options);

        // A stamp for a DIFFERENT set is not good enough.
        $user->forceFill(['ses_config_set' => 'sendscape-v0'])->save();
        $this->core->send($user->fresh(), $this->payload());
        $this->assertArrayNotHasKey('configuration_set', $this->fake->options);

        // Associated: both go.
        $user->forceFill(['ses_config_set' => 'sendscape-v1'])->save();
        $this->core->send($user->fresh(), $this->payload());
        $this->assertSame("user-{$user->id}", $this->fake->tenant);
        $this->assertSame('sendscape-v1', $this->fake->options['configuration_set']);
    }

    public function test_the_raw_and_broadcast_paths_carry_the_set_too(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        [$user, $domain] = $this->userWithDomain(['track_clicks' => true]);

        $this->core->send($user, ['from' => 'hello@example.com', 'to' => ['user@dest.com'], 'raw' => "From: hello@example.com\r\nTo: user@dest.com\r\nSubject: raw\r\n\r\nhi"], 'smtp');
        $this->assertNull($this->fake->rawTenant);
        $this->assertSame('sendscape-v1', $this->fake->rawOptions['configuration_set']);
        $this->assertSame(['opens' => false, 'clicks' => true], $this->fake->rawOptions['tracking']);

        $this->fake->options = [];
        $this->core->sendBroadcast($user, $domain, ['from' => 'news@example.com', 'to' => 'user@dest.com', 'subject' => 'News', 'html' => '<p>x</p>']);
        $this->assertSame('sendscape-v1', $this->fake->options['configuration_set']);
        $this->assertSame(['opens' => false, 'clicks' => true], $this->fake->options['tracking']);
    }

    public function test_a_refused_configuration_set_is_retried_without_it_and_trips_the_breaker(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        [$user] = $this->userWithDomain();
        $this->fake->refuseSet = ['AccessDeniedException', "User 'arn:aws:iam::1:user/SendscapeSES' is not authorized to perform 'ses:ApplyTrackingConfigurationOverrides'"];

        $log = $this->core->send($user, $this->payload());

        $this->assertSame('accepted', $log->status, 'the customer never sees the IAM gap');
        $this->assertCount(2, $this->fake->calls);
        $this->assertSame('sendscape-v1', $this->fake->calls[0]['configuration_set']);
        $this->assertArrayNotHasKey('configuration_set', $this->fake->calls[1]);

        // Breaker: the next send skips the set with a single SES call.
        $this->fake->calls = [];
        $this->core->send($user, $this->payload());
        $this->assertCount(1, $this->fake->calls);
        $this->assertArrayNotHasKey('configuration_set', $this->fake->calls[0]);

        // Ten minutes later the set is tried again.
        $this->travel(11)->minutes();
        $this->fake->refuseSet = null;
        $this->fake->calls = [];
        $this->core->send($user, $this->payload());
        $this->assertSame('sendscape-v1', $this->fake->calls[0]['configuration_set']);
    }

    public function test_other_ses_errors_still_fail_the_send(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        [$user] = $this->userWithDomain();
        $this->fake->refuseSet = ['AccessDeniedException', "User is not authorized to perform 'ses:SendEmail'"];

        try {
            $this->core->send($user, $this->payload());
            $this->fail('expected provider_error');
        } catch (SendRejected $e) {
            $this->assertSame('provider_error', $e->reason);
            $this->assertStringNotContainsStringIgnoringCase('ses', $e->getMessage());
        }
        // The send log is customer-visible (dashboard, API, email.failed
        // webhook): the provider's raw text - here an IAM refusal naming an
        // action - must never be stored there.
        $error = SendLog::sole()->error;
        $this->assertSame(SendCore::PROVIDER_ERROR_LOG, $error);
        $this->assertStringNotContainsString('not authorized', $error);
        $this->assertCount(1, $this->fake->calls, 'no retry for an error that is not about the set');
        $this->assertFalse(Cache::has(SendCore::SET_BREAKER_KEY));
    }

    public function test_sandbox_sends_never_reach_ses(): void
    {
        config(['services.ses.configuration_set' => 'sendscape-v1']);
        [$user] = $this->userWithDomain();

        $this->core->send($user, $this->payload(['to' => ['delivered@sandbox.sendscape.ai']]));

        $this->assertSame('UNSET', $this->fake->tenant);
        $this->assertSame([], $this->fake->options);
    }
}
