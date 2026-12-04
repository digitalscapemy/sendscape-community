<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInboundEmail;
use App\Services\S3Config;
use App\Services\SesEventProcessor;
use App\Support\SesRegions;
use Aws\Sns\Message as SnsMessage;
use Aws\Sns\MessageValidator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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

        // Verify the SNS signature so nobody can forge bounce/complaint events
        // (which would let an attacker suppress addresses or trip the kill switch).
        // The SDK's default cert fetcher uses file_get_contents(), which is flaky
        // in containers - hand it an HTTP-client fetcher instead.
        if (config('services.sns.verify_signature')) {
            try {
                $validator = new MessageValidator(
                    fn (string $certUrl) => Http::get($certUrl)->body()
                );
                $validator->validate(SnsMessage::fromJsonString($raw));
            } catch (\Throwable $e) {
                Log::warning('SNS signature validation failed', [
                    'exception' => get_class($e),
                    'error' => $e->getMessage(),
                ]);

                return response('invalid signature', 403);
            }
        }

        // Only accept events for our own SES topic. The signature above proves
        // the message is AWS-signed, but not that it came from OUR topic - an
        // attacker can subscribe this endpoint to a topic in their own account
        // and publish validly-signed forgeries. This check also gates the
        // SubscribeURL fetch below, preventing SSRF via a foreign handshake.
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

        $type = $request->header('x-amz-sns-message-type', $body['Type'] ?? '');

        // SNS subscription handshake: confirm by visiting the SubscribeURL.
        if ($type === 'SubscriptionConfirmation') {
            if (! empty($body['SubscribeURL'])) {
                Http::get($body['SubscribeURL']);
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

    protected function handleSesEvent(array $message): void
    {
        $this->events->handle($message);
    }
}
