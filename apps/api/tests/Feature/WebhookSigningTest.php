<?php

namespace Tests\Feature;

use App\Support\WebhookSignature;
use Tests\TestCase;

class WebhookSigningTest extends TestCase
{
    public function test_the_documented_verification_accepts_a_fresh_signature_and_rejects_tampering(): void
    {
        $secret = 'whsec_test';
        $body = '{"type":"email.sent","data":{"id":1}}';
        $ts = now()->getTimestamp();

        $headers = WebhookSignature::headers($secret, $body, 'email.sent', 'evt_1', 42, $ts);

        $this->assertSame('v1='.hash_hmac('sha256', "{$ts}.{$body}", $secret), $headers['Sendscape-Signature']);
        $this->assertSame('42', $headers['Sendscape-Delivery-Id']);
        $this->assertTrue(WebhookSignature::verify($secret, $body, (string) $ts, $headers['Sendscape-Signature']));

        $this->assertFalse(WebhookSignature::verify('whsec_other', $body, (string) $ts, $headers['Sendscape-Signature']));
        $this->assertFalse(WebhookSignature::verify($secret, $body.' ', (string) $ts, $headers['Sendscape-Signature']));
        $this->assertFalse(WebhookSignature::verify($secret, $body, (string) ($ts - 301), $headers['Sendscape-Signature']));
        $this->assertFalse(WebhookSignature::verify($secret, $body, 'abc', $headers['Sendscape-Signature']));
    }
}
