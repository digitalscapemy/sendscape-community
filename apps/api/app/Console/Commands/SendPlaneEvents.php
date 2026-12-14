<?php

namespace App\Console\Commands;

use App\Models\SendLog;
use App\Services\SendCore;
use App\Services\SendPlane;
use App\Services\SesEventProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * SES events (Bounce, Complaint, Delivery, Open, Click, ...) pulled from the
 * cell's events queue - SNS delivers them there raw - into the same
 * SesEventProcessor the HTTP webhook uses. Pulling at our own pace instead of
 * taking an HTTP request per event is what keeps a large blast's feedback
 * from flooding the web server.
 *
 * The webhook may keep receiving the same events during the transition;
 * every handler is idempotent.
 *
 * An event for a message the plane sent carries the `sl` tag (the send log
 * id). If that log's result is not in yet (still `queued`, no message id to
 * match on) the event is put back for a few seconds; after
 * sendplane.max_event_receives tries the log is marked accepted with the
 * event's message id and the event applied - SES producing an event is proof
 * it accepted the message.
 */
class SendPlaneEvents extends Command
{
    protected $signature = 'sendplane:events
        {--region= : One region (default: every region that consumes events)}
        {--max-time=55 : Seconds to keep polling}
        {--slot=1 : Parallel instance number (only names the mutex)}';

    protected $description = 'Process SES events from the send plane events queue';

    public function handle(SendPlane $plane, SesEventProcessor $events, SendCore $core): int
    {
        $regions = $this->option('region')
            ? [(string) $this->option('region')]
            : array_values(array_filter(array_keys((array) config('sendplane.stacks')), fn ($r) => $plane->consumesEvents($r)));
        $regions = array_values(array_filter($regions, fn ($r) => $plane->configured($r)));
        if ($regions === []) {
            return self::SUCCESS;
        }

        $until = microtime(true) + max(1, (int) $this->option('max-time'));
        $retry = (int) config('sendplane.event_retry_seconds', 15);
        $maxReceives = (int) config('sendplane.max_event_receives', 20);
        $handled = 0;

        while (microtime(true) < $until) {
            $idle = true;
            foreach ($regions as $region) {
                $messages = $plane->receive($region, 'events', 10, count($regions) > 1 ? 1 : (int) min(20, max(1, $until - microtime(true))));
                if ($messages === []) {
                    continue;
                }
                $idle = false;

                $done = [];
                foreach ($messages as $m) {
                    $event = self::decode($m['body']);
                    if ($event === null) {
                        Log::warning('Send plane: unreadable SES event dropped', ['region' => $region, 'body' => mb_substr($m['body'], 0, 200)]);
                        $done[] = $m['receipt'];

                        continue;
                    }

                    try {
                        $sl = (int) ($event['mail']['tags']['sl'][0] ?? 0);
                        $log = $sl > 0 ? SendLog::with('domain')->find($sl) : null;
                        if ($log && $log->status === 'queued' && self::eventIsFor($event, $log, $region)) {
                            if ($m['receives'] < $maxReceives) {
                                $plane->retryLater($region, 'events', $m['receipt'], $retry);

                                continue;
                            }
                            $core->applyPlaneResult(['send_log_id' => $sl, 'status' => 'accepted', 'message_id' => $event['mail']['messageId'] ?? null]);
                        }

                        $events->handle($event);
                        $handled++;
                        $done[] = $m['receipt'];
                    } catch (\Throwable $e) {
                        Log::error('Send plane: SES event not processed', ['region' => $region, 'error' => $e->getMessage()]);
                    }
                }
                if ($done !== []) {
                    $plane->delete($region, 'events', $done);
                }
            }
            if ($idle && count($regions) > 1) {
                usleep(500_000);
            }
        }

        if ($handled > 0) {
            $this->info("sendplane:events: {$handled} event(s) processed.");
        }

        return self::SUCCESS;
    }

    /**
     * The `sl` tag is only a hint: before a fallback marks a log accepted,
     * the event must really be about that message - a plane broadcast in
     * this region, to the log's recipient, from the log's sender (a domain
     * the log's account verified). Customer sends cannot carry `sl` either
     * (SendCore::RESERVED_TAGS), but this check does not rely on that.
     *
     * @param  array<string, mixed>  $event
     */
    public static function eventIsFor(array $event, SendLog $log, string $region): bool
    {
        $mail = (array) ($event['mail'] ?? []);
        $destination = array_map(fn ($a) => strtolower(trim((string) $a)), (array) ($mail['destination'] ?? []));
        $source = strtolower((string) ($mail['source'] ?? ''));
        $from = strtolower((string) $log->from_address);

        return $log->channel === 'broadcast'
            && $log->domain?->region === $region
            && is_string($mail['messageId'] ?? null) && $mail['messageId'] !== ''
            && in_array(strtolower((string) $log->to_address), $destination, true)
            && $from !== '' && ($source === $from || str_ends_with($source, '<'.$from.'>'));
    }

    /**
     * The SES record: raw delivery puts it straight in the body; a
     * non-raw subscription wraps it in an SNS envelope - accept both.
     *
     * @return array<string, mixed>|null
     */
    public static function decode(string $body): ?array
    {
        $data = json_decode($body, true);
        if (is_array($data) && ($data['Type'] ?? null) === 'Notification' && is_string($data['Message'] ?? null)) {
            $data = json_decode($data['Message'], true);
        }

        return is_array($data) && (isset($data['eventType']) || isset($data['notificationType'])) ? $data : null;
    }
}
