<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInboundEmail;
use App\Services\S3Config;
use App\Services\SesEventProcessor;
use App\Support\SesRegions;
use App\Support\SignatureVerification;
use Aws\Sns\Message as SnsMessage;
use Aws\Sns\MessageValidator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Receives SES bounce/complaint/delivery notifications via SNS. This is the
 * non-negotiable account-protection plumbing: bad addresses get suppressed
 * automatically and bad senders get flagged.
 */
class SnsController extends Controller
{
    public function __construct(protected SesEventProcessor $events) {}

    public function handle(Request $request): Response
    {
        $raw = $request->getContent();
        $body = json_decode($raw, true) ?: [];

        // Only accept events for our own SES topic. The signature below proves
        // the message is AWS-signed, but not that it came from OUR topic - an
        // attacker can subscribe this endpoint to a topic in their own account
        // and publish validly-signed forgeries. This check also gates the
        // SubscribeURL fetch below, preventing SSRF via a foreign handshake.
        // It runs BEFORE the signature check so a foreign or junk message never
        // makes us fetch a certificate. TopicArn is part of the signed string,
        // so the verification below still binds it.
        // One topic per SES region (SesRegions::topicArns()), plus the
        // inbound receipt rule's topic.
        $inboundTopic = app(S3Config::class)->topicArn() ?: null;
        $expectedTopics = array_values(array_filter(array_merge(SesRegions::topicArns(), [$inboundTopic])));
        $topicArn = $body['TopicArn'] ?? null;

        if ($expectedTopics) {
            if (! in_array($topicArn, $expectedTopics, true)) {
                Log::warning('SNS message rejected: unexpected TopicArn', ['topic' => $topicArn]);

                return response('unexpected topic', 403);
            }
        } else {
            Log::warning('SNS_TOPIC_ARN is not configured; TopicArn validation is disabled.');
        }

        // Verify the SNS signature so nobody can forge bounce/complaint events
        // (which would let an attacker suppress addresses or trip the kill switch).
        // The SDK's default cert fetcher uses file_get_contents(), which is flaky
        // in containers - hand it an HTTP-client fetcher instead.
        if (SignatureVerification::required('services.sns.verify_signature', 'SNS_VERIFY_SIGNATURE')) {
            try {
                $validator = new MessageValidator(fn (string $certUrl) => $this->signingCert($certUrl));
                $validator->validate(SnsMessage::fromJsonString($raw));
            } catch (\Throwable $e) {
                Log::warning('SNS signature validation failed', [
                    'exception' => get_class($e),
                    'error' => $e->getMessage(),
                ]);

                return response('invalid signature', 403);
            }
        }

        $type = $request->header('x-amz-sns-message-type', $body['Type'] ?? '');

        // SNS subscription handshake: confirm by visiting the SubscribeURL.
        if ($type === 'SubscriptionConfirmation') {
            if (! empty($body['SubscribeURL'])) {
                Http::timeout(5)->get($body['SubscribeURL']);
                Log::info('SNS subscription confirmed');
            }

            return response('ok');
        }

        if ($type === 'Notification') {
            $message = json_decode($body['Message'] ?? '{}', true) ?: [];

            // Received mail goes to the queue: it reads S3 and may be large,
            // and SNS wants a quick 200. Only from the inbound topic - a
            // feedback topic never carries customer mail.
            if (($message['notificationType'] ?? null) === 'Received') {
                if ($inboundTopic !== null && $topicArn === $inboundTopic) {
                    ProcessInboundEmail::dispatch($message);
                } else {
                    Log::warning('SNS Received notification on a non-inbound topic', ['topic' => $topicArn]);
                }

                return response('ok');
            }

            $this->handleSesEvent($message);
        }

        return response('ok');
    }

    /**
     * Fetch (and cache) an SNS signing certificate. Only an https URL on
     * sns.<region>.amazonaws.com is ever fetched - the SDK checks this too,
     * but this is the line that actually makes the outbound request. Certs
     * rotate rarely and the URL names the cert, so a day's cache per URL
     * turns a webhook flood into zero outbound calls. A failed fetch is
     * never cached.
     */
    protected function signingCert(string $certUrl): string
    {
        $parts = parse_url($certUrl) ?: [];

        if (($parts['scheme'] ?? null) !== 'https'
            || isset($parts['port']) || isset($parts['user'])
            || ! preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', strtolower($parts['host'] ?? ''))) {
            throw new \RuntimeException('Refusing to fetch an SNS signing certificate from an unexpected host.');
        }

        $key = 'sns:cert:'.sha1($certUrl);

        if (is_string($cached = Cache::get($key)) && $cached !== '') {
            return $cached;
        }

        $response = Http::timeout(5)->connectTimeout(3)->withoutRedirecting()->get($certUrl);
        $pem = $response->successful() ? $response->body() : '';

        if (! str_contains($pem, 'BEGIN CERTIFICATE')) {
            throw new \RuntimeException('Could not fetch the SNS signing certificate.');
        }

        Cache::put($key, $pem, now()->addDay());

        return $pem;
    }

    protected function handleSesEvent(array $message): void
    {
        $this->events->handle($message);
    }
}
