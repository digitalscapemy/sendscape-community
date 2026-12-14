<?php

namespace App\Services;

use Aws\Lambda\LambdaClient;
use Aws\S3\S3Client;
use Aws\Sqs\SqsClient;
use GuzzleHttp\Promise\Each;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The Laravel side of a region's send plane cell (infra/send-plane):
 * SQS send queue -> Lambda sender -> SES, results and SES events back
 * through SQS. This class only moves messages; every rail (kill switch,
 * domain, suppression, quota, pacing) still runs in SendCore before a
 * message is handed over, and outcomes are applied by SendCore too.
 *
 * Pacing stays HERE, not in Lambda: a broadcast is handed over at the
 * region's bulk rate through the same RegionThrottle counters the direct
 * transactional sends use, so the two together never exceed the SES rate.
 * The Lambda pool is sized as capacity (syncConcurrency) and only caps a
 * burst after a backlog.
 *
 * Credentials are the same keys as SES (services.ses) - IAM user
 * SendscapeSES with the `sendscape-queue` policy.
 */
class SendPlane
{
    public const MESSAGE_VERSION = 2;

    /** @var array<string, array<int, string>> region => send_log_id => JSON body */
    protected array $buffer = [];

    /** @var array<string, object> */
    protected array $clients = [];

    /** Test seam: an Aws\MockHandler (or any SDK handler) for every client. */
    public $handler = null;

    public function __construct(protected RegionConfig $config) {}

    public function stack(?string $region): ?string
    {
        $stacks = (array) config('sendplane.stacks', []);

        return $region !== null && isset($stacks[$region]) ? (string) $stacks[$region] : null;
    }

    /** A cell exists for $region (env) and the account id needed for its URLs is known. */
    public function configured(?string $region): bool
    {
        return $this->stack($region) !== null && (string) config('services.ses.account_id') !== '';
    }

    /** Broadcasts from $region go through its cell right now. */
    public function active(?string $region): bool
    {
        return $region !== null
            && $this->configured($region)
            && $this->config->forRegion($region)['send_mode'] === 'sqs';
    }

    /**
     * Pull SES events from the cell's events queue: always for a region
     * sending through the plane (its results race the events), and for any
     * configured region once SENDPLANE_EVENTS is on - set it BEFORE removing
     * the HTTP webhook subscription, or events are lost.
     */
    public function consumesEvents(?string $region): bool
    {
        return $this->configured($region) && ($this->active($region) || (bool) config('sendplane.events', false));
    }

    public function queueUrl(string $region, string $queue): string
    {
        return sprintf('https://sqs.%s.amazonaws.com/%s/%s-%s', $region, config('services.ses.account_id'), $this->stack($region), $queue);
    }

    public function bucket(string $region): string
    {
        return $this->stack($region).'-payload-'.config('services.ses.account_id');
    }

    public function functionName(string $region): string
    {
        return $this->stack($region).'-sender';
    }

    // ---- templates -------------------------------------------------------

    /**
     * Upload a broadcast template once and answer its key. Content-addressed
     * (the hash covers html, subject and the SES base args), so a changed
     * tenant stamp or plan mid-broadcast simply yields a new key, and an
     * upload is never repeated for the same content. The bucket keeps tpl/
     * for 30 days.
     *
     * @param  array{base: array<string, mixed>, html: string, subject: string, text?: ?string}  $template
     */
    public function ensureTemplate(string $region, int $broadcastId, array $template): string
    {
        $json = json_encode($template, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $key = "tpl/{$broadcastId}-".hash('sha256', $json).'.json';
        $memo = "sendplane:tpl:{$region}:{$key}";

        if (Cache::has($memo)) {
            return $key;
        }

        $this->s3($region)->putObject([
            'Bucket' => $this->bucket($region),
            'Key' => $key,
            'Body' => $json,
            'ContentType' => 'application/json',
        ]);
        Cache::put($memo, true, now()->addDays(3));

        return $key;
    }

    // ---- send queue ------------------------------------------------------

    /** @param  array<string, mixed>  $message  without v / send_log_id (added here) */
    public function push(string $region, int $sendLogId, array $message): void
    {
        $this->buffer[$region][$sendLogId] = json_encode(
            ['v' => self::MESSAGE_VERSION, 'send_log_id' => $sendLogId] + $message,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    public function buffered(): int
    {
        return array_sum(array_map('count', $this->buffer));
    }

    /**
     * Hand every buffered message to its region's send queue: batches of 10,
     * several in flight at once. Answers which send logs made it and which
     * did not - a message SQS did not take was never sent, so the caller
     * may treat it as not attempted.
     *
     * @return array{sent: list<int>, failed: list<int>}
     */
    public function flush(): array
    {
        $sent = [];
        $failed = [];
        $buffer = $this->buffer;
        $this->buffer = [];

        $batches = function () use ($buffer, &$sent, &$failed) {
            foreach ($buffer as $region => $messages) {
                $url = $this->queueUrl($region, 'send');
                foreach (array_chunk($messages, 10, true) as $batch) {
                    $entries = [];
                    foreach ($batch as $id => $body) {
                        $entries[] = ['Id' => 'm'.$id, 'MessageBody' => $body];
                    }
                    $ids = array_keys($batch);

                    yield $this->sqs($region)->sendMessageBatchAsync(['QueueUrl' => $url, 'Entries' => $entries])
                        ->then(function ($result) use ($ids, &$sent, &$failed) {
                            $ok = array_map(fn ($e) => (int) substr((string) $e['Id'], 1), (array) ($result['Successful'] ?? []));
                            foreach ($ids as $id) {
                                in_array($id, $ok, true) ? $sent[] = $id : $failed[] = $id;
                            }
                            if (! empty($result['Failed'])) {
                                Log::warning('Send plane: SQS refused part of a batch', ['failed' => array_slice((array) $result['Failed'], 0, 3)]);
                            }
                        }, function ($reason) use ($ids, &$failed) {
                            array_push($failed, ...$ids);
                            Log::error('Send plane: SendMessageBatch failed', ['error' => $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason]);
                        });
                }
            }
        };

        Each::ofLimit($batches(), max(1, (int) config('sendplane.flush_concurrency', 8)))->wait();

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** Messages waiting in the send queue (not yet picked up by Lambda). Cached 2s. */
    public function backlog(string $region): int
    {
        return (int) Cache::remember("sendplane:backlog:{$region}", 2, function () use ($region) {
            $attrs = $this->sqs($region)->getQueueAttributes([
                'QueueUrl' => $this->queueUrl($region, 'send'),
                'AttributeNames' => ['ApproximateNumberOfMessages'],
            ])['Attributes'] ?? [];

            return (int) ($attrs['ApproximateNumberOfMessages'] ?? 0);
        });
    }

    /** How many messages the queue may hold before enqueueing pauses. */
    public function backlogLimit(?int $bulkRate): int
    {
        $rate = $bulkRate ?: 50;

        return max(50, $rate * max(1, (int) config('sendplane.backlog_seconds', 10)));
    }

    // ---- results / events ------------------------------------------------

    /** @return list<array{receipt: string, body: string, receives: int}> */
    public function receive(string $region, string $queue, int $max = 10, int $waitSeconds = 20): array
    {
        $result = $this->sqs($region)->receiveMessage([
            'QueueUrl' => $this->queueUrl($region, $queue),
            'MaxNumberOfMessages' => max(1, min(10, $max)),
            'WaitTimeSeconds' => max(0, min(20, $waitSeconds)),
            'MessageSystemAttributeNames' => ['ApproximateReceiveCount'],
        ]);

        return array_map(fn ($m) => [
            'receipt' => (string) $m['ReceiptHandle'],
            'body' => (string) $m['Body'],
            'receives' => (int) ($m['Attributes']['ApproximateReceiveCount'] ?? 1),
        ], (array) ($result['Messages'] ?? []));
    }

    /** @param  list<string>  $receipts */
    public function delete(string $region, string $queue, array $receipts): void
    {
        foreach (array_chunk(array_values($receipts), 10) as $i => $chunk) {
            $entries = array_map(fn ($r, $n) => ['Id' => "d{$i}_{$n}", 'ReceiptHandle' => $r], $chunk, array_keys($chunk));
            $this->sqs($region)->deleteMessageBatch(['QueueUrl' => $this->queueUrl($region, $queue), 'Entries' => $entries]);
        }
    }

    public function retryLater(string $region, string $queue, string $receipt, int $seconds): void
    {
        $this->sqs($region)->changeMessageVisibility([
            'QueueUrl' => $this->queueUrl($region, $queue),
            'ReceiptHandle' => $receipt,
            'VisibilityTimeout' => max(0, min(43200, $seconds)),
        ]);
    }

    // ---- Lambda concurrency ---------------------------------------------

    /**
     * Lambda instances the cell needs for the region's bulk rate: capacity
     * with room to catch up, never more than the account can spare.
     */
    public function desiredConcurrency(string $region, ?int $accountLimit = null): int
    {
        $bulk = app(RegionThrottle::class)->limitsFor($region, RegionThrottle::BULK)['rate'] ?? 50;
        $want = (int) ceil($bulk / max(1, (int) config('sendplane.per_instance_rate', 20))) + 1;
        $ceiling = (int) config('sendplane.max_concurrency', 100);
        if ($accountLimit !== null) {
            $ceiling = min($ceiling, $accountLimit - (int) config('sendplane.account_headroom', 2));
        }

        return max((int) config('sendplane.min_concurrency', 2), min($want, $ceiling));
    }

    /**
     * Point the sender's MaximumConcurrency at desiredConcurrency(). Safe to
     * run any time (the scheduler runs it every five minutes, so a stack
     * redeploy that resets the template default heals itself).
     *
     * @return array{uuid: string, from: ?int, to: int, account_limit: ?int, changed: bool}
     */
    public function syncConcurrency(string $region): array
    {
        $lambda = $this->lambda($region);

        $accountLimit = null;
        try {
            $accountLimit = (int) ($lambda->getAccountSettings()['AccountLimit']['ConcurrentExecutions'] ?? 0) ?: null;
        } catch (\Throwable $e) {
            Log::warning('Send plane: could not read the Lambda account limit', ['region' => $region, 'error' => $e->getMessage()]);
        }

        $mapping = $lambda->listEventSourceMappings(['FunctionName' => $this->functionName($region)])['EventSourceMappings'][0] ?? null;
        if (! $mapping) {
            throw new \RuntimeException("No event source mapping on {$this->functionName($region)}.");
        }

        $from = isset($mapping['ScalingConfig']['MaximumConcurrency']) ? (int) $mapping['ScalingConfig']['MaximumConcurrency'] : null;
        $to = $this->desiredConcurrency($region, $accountLimit);

        if ($from !== $to) {
            $lambda->updateEventSourceMapping([
                'UUID' => $mapping['UUID'],
                'ScalingConfig' => ['MaximumConcurrency' => $to],
            ]);
        }

        return ['uuid' => (string) $mapping['UUID'], 'from' => $from, 'to' => $to, 'account_limit' => $accountLimit, 'changed' => $from !== $to];
    }

    /**
     * Queue depths for Superadmin > Regions. Never throws, cached 15s.
     *
     * @return array<string, mixed>|null
     */
    public function status(string $region): ?array
    {
        if (! $this->configured($region)) {
            return null;
        }

        return Cache::remember("sendplane:status:{$region}", 15, function () use ($region) {
            $out = ['stack' => $this->stack($region)];
            foreach (['send', 'send-dlq', 'results', 'events'] as $queue) {
                try {
                    $a = $this->sqs($region)->getQueueAttributes([
                        'QueueUrl' => $this->queueUrl($region, $queue),
                        'AttributeNames' => ['ApproximateNumberOfMessages', 'ApproximateNumberOfMessagesNotVisible'],
                    ])['Attributes'] ?? [];
                    $out['queues'][$queue] = [
                        'waiting' => (int) ($a['ApproximateNumberOfMessages'] ?? 0),
                        'in_flight' => (int) ($a['ApproximateNumberOfMessagesNotVisible'] ?? 0),
                    ];
                } catch (\Throwable) {
                    $out['queues'][$queue] = null;
                }
            }

            return $out;
        });
    }

    // ---- clients ---------------------------------------------------------

    public function sqs(string $region): SqsClient
    {
        return $this->clients["sqs:{$region}"] ??= new SqsClient($this->clientConfig($region));
    }

    public function s3(string $region): S3Client
    {
        return $this->clients["s3:{$region}"] ??= new S3Client($this->clientConfig($region));
    }

    public function lambda(string $region): LambdaClient
    {
        return $this->clients["lambda:{$region}"] ??= new LambdaClient($this->clientConfig($region));
    }

    /** @return array<string, mixed> */
    protected function clientConfig(string $region): array
    {
        $config = [
            'version' => 'latest',
            'region' => $region,
            'http' => ['connect_timeout' => 5, 'timeout' => 30],
        ];
        if (config('services.ses.key') && config('services.ses.secret')) {
            $config['credentials'] = ['key' => config('services.ses.key'), 'secret' => config('services.ses.secret')];
        }
        if ($this->handler !== null) {
            $config['handler'] = $this->handler;
            $config['credentials'] = ['key' => 'test', 'secret' => 'test'];
        }

        return $config;
    }
}
