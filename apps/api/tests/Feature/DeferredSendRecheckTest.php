<?php

namespace Tests\Feature;

use App\Models\DeferredSend;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\SendLog;
use App\Models\User;
use App\Services\SendCore;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * M12: a parked (queued) message re-checks the domain kill switch and the
 * recipients' suppressions before it goes out; a refusal is recorded and the
 * quota handed back. L17: the refund lands in the bucket the send was
 * reserved in, not the day the refusal happened.
 */
class DeferredSendRecheckTest extends TestCase
{
    use RefreshDatabase;

    protected SendCore $core;

    protected SesClient $ses;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->ses = new class extends SesClient
        {
            public array $calls = [];

            public function __construct() {}

            public function forRegion(?string $region): static
            {
                return $this;
            }

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->calls[] = $to;

                return 'msg-'.count($this->calls);
            }
        };
        $this->core = new SendCore($this->ses);
        $this->app->instance(SendCore::class, $this->core);
    }

    /** A fast-lane user, so every send parks as `queued` with quota reserved. */
    protected function queuedSend(): array
    {
        $user = User::factory()->create(['daily_limit' => 1000, 'monthly_limit' => 10000]);
        $domain = Domain::create([
            'user_id' => $user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        $domain->forceFill(['fast_lane_at' => now()])->save();

        $log = $this->core->send($user, ['from' => 'hi@example.com', 'to' => ['a@dest.com', 'b@dest.com'], 'subject' => 'Hi', 'html' => '<p>Hi</p>']);
        $this->assertSame('queued', $log->status);
        $this->assertSame(2, QuotaCounter::currentDayCount($user));

        return [$user, $domain, $log, DeferredSend::sole()];
    }

    public function test_a_domain_disabled_while_the_message_waited_stops_it(): void
    {
        [$user, $domain, $log, $deferred] = $this->queuedSend();
        $domain->forceFill(['disabled_at' => now()])->save();

        $this->assertNull($this->core->deliverDeferred($deferred));

        $this->assertCount(0, $this->ses->calls);
        $this->assertSame('rejected', $log->fresh()->status);
        $this->assertStringStartsWith('domain_disabled', $log->fresh()->error);
        $this->assertSame(0, QuotaCounter::currentDayCount($user), 'quota handed back');
        $this->assertSame(0, DeferredSend::count());
    }

    public function test_a_recipient_suppressed_while_the_message_waited_stops_it(): void
    {
        [$user, , $log, $deferred] = $this->queuedSend();
        $user->suppressions()->create(['address' => 'B@dest.com', 'reason' => 'bounce']);

        $this->assertNull($this->core->deliverDeferred($deferred));

        $this->assertCount(0, $this->ses->calls);
        $this->assertSame('rejected', $log->fresh()->status);
        $this->assertStringStartsWith('recipient_suppressed', $log->fresh()->error);
        $this->assertSame(0, QuotaCounter::currentDayCount($user));
    }

    public function test_a_clean_parked_message_still_goes_out(): void
    {
        [, , $log, $deferred] = $this->queuedSend();

        $this->assertNull($this->core->deliverDeferred($deferred));

        $this->assertCount(1, $this->ses->calls);
        $this->assertSame('accepted', $log->fresh()->status);
    }

    public function test_the_refund_goes_back_to_the_day_it_was_reserved(): void
    {
        [$user, $domain, , $deferred] = $this->queuedSend();
        $reservedOn = now()->copy();

        $this->travel(2)->days();
        $domain->forceFill(['disabled_at' => now()])->save();
        $this->core->deliverDeferred($deferred->fresh());

        $this->travelTo($reservedOn);
        $this->assertSame(0, QuotaCounter::currentDayCount($user), 'the reservation day is released');
        $this->assertSame(0, SendLog::where('status', 'accepted')->count());
    }
}
