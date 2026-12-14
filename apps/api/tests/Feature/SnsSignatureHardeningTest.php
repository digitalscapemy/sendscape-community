<?php

namespace Tests\Feature;

use App\Support\SignatureVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * L6 - the TopicArn allow-list runs before any signing-cert fetch, the cert
 * is only fetched from sns.<region>.amazonaws.com over https, with a timeout,
 * and cached per URL.
 * L15 - SNS_VERIFY_SIGNATURE=false is ignored in production.
 */
class SnsSignatureHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected string $topic = 'arn:aws:sns:ap-southeast-1:123456789012:sendscape-ses-events';

    protected string $certUrl = 'https://sns.ap-southeast-1.amazonaws.com/SimpleNotificationService-abc.pem';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sns.verify_signature' => true,
            'services.sns.topic_arn' => $this->topic,
        ]);
        SignatureVerification::resetReported();
    }

    protected function signedLooking(array $overrides = []): array
    {
        return array_merge([
            'Type' => 'Notification',
            'MessageId' => 'm-1',
            'TopicArn' => $this->topic,
            'Message' => json_encode(['notificationType' => 'Delivery', 'mail' => ['messageId' => 'x']]),
            'Timestamp' => '2026-12-07T00:00:00.000Z',
            'SignatureVersion' => '1',
            'Signature' => base64_encode('not-a-real-signature'),
            'SigningCertURL' => $this->certUrl,
        ], $overrides);
    }

    public function test_foreign_topic_is_rejected_before_any_cert_fetch(): void
    {
        Http::fake();

        $this->postJson('/api/webhooks/sns', $this->signedLooking([
            'TopicArn' => 'arn:aws:sns:us-east-1:999999999999:attacker',
        ]))->assertStatus(403)->assertSee('unexpected topic');

        Http::assertNothingSent();
    }

    public function test_cert_from_a_non_sns_host_is_never_fetched(): void
    {
        Http::fake();

        foreach ([
            'https://evil.example.com/cert.pem',
            'http://sns.ap-southeast-1.amazonaws.com/cert.pem',
            'https://sns.ap-southeast-1.amazonaws.com.evil.com/cert.pem',
        ] as $url) {
            $this->postJson('/api/webhooks/sns', $this->signedLooking(['SigningCertURL' => $url]))
                ->assertStatus(403);
        }

        Http::assertNothingSent();
    }

    public function test_signing_cert_is_cached_per_url(): void
    {
        Http::fake([
            'sns.ap-southeast-1.amazonaws.com/*' => Http::response("-----BEGIN CERTIFICATE-----\nbogus\n-----END CERTIFICATE-----\n"),
        ]);

        // The bogus cert fails verification, but the fetch itself is cached.
        $this->postJson('/api/webhooks/sns', $this->signedLooking())->assertStatus(403);
        $this->postJson('/api/webhooks/sns', $this->signedLooking())->assertStatus(403);

        Http::assertSentCount(1);
    }

    public function test_failed_cert_fetch_is_not_cached(): void
    {
        Http::fake([
            'sns.ap-southeast-1.amazonaws.com/*' => Http::response('nope', 500),
        ]);

        $this->postJson('/api/webhooks/sns', $this->signedLooking())->assertStatus(403);
        $this->postJson('/api/webhooks/sns', $this->signedLooking())->assertStatus(403);

        Http::assertSentCount(2);
    }

    public function test_disabling_verification_is_ignored_in_production(): void
    {
        config(['services.sns.verify_signature' => false]);
        $this->app['env'] = 'production';
        Http::fake();
        Log::spy();

        $this->postJson('/api/webhooks/sns', $this->signedLooking([
            'SigningCertURL' => 'https://evil.example.com/cert.pem',
        ]))->assertStatus(403)->assertSee('invalid signature');

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => str_contains($message, 'SNS_VERIFY_SIGNATURE=false is ignored'))
            ->once();
    }

    public function test_disabling_verification_still_works_outside_production(): void
    {
        config(['services.sns.verify_signature' => false]);
        Http::fake();

        $this->postJson('/api/webhooks/sns', $this->signedLooking([
            'SigningCertURL' => 'https://evil.example.com/cert.pem',
        ]))->assertOk();

        Http::assertNothingSent();
    }
}
