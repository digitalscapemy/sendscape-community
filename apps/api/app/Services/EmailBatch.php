<?php

namespace App\Services;

use App\Exceptions\SendRejected;
use App\Http\Controllers\Api\Concerns\EnforcesKeyDomain;
use App\Models\ApiKey;
use App\Models\User;
use App\Support\EmailPayload;
use Illuminate\Validation\ValidationException;

/**
 * Up to 100 messages in one call - POST /v1/emails/batch and the MCP
 * send_batch_emails tool.
 *
 * Validation is all-or-nothing (every message is checked before any is
 * sent, and one bad message fails the whole call with index-keyed errors);
 * sending is per message, each with its own quota unit and its own result,
 * so one suppressed recipient never sinks the other 99. A verdict that
 * applies to the account rather than the message (paused, quota exhausted)
 * ends the batch early: the rest would only fail the same way, and writing
 * 99 more rejected rows helps nobody. Attachments are refused here to keep
 * one request body bounded - send them one at a time.
 */
class EmailBatch
{
    use EnforcesKeyDomain;

    public const MAX_MESSAGES = 100;

    /** Reasons about the account, not the message: the remainder is filled without sending. */
    protected const ABORT_REASONS = ['account_paused', 'tenant_paused', 'sending_unavailable', 'quota_exceeded', 'custom_limit_reached'];

    public function __construct(protected SendCore $core) {}

    /**
     * @return array{0: int, 1: array<string, mixed>} HTTP status and body
     */
    public function run(User $user, ?ApiKey $key, mixed $items, string $channel = 'api'): array
    {
        if (! is_array($items) || $items === [] || ! array_is_list($items) || count($items) > self::MAX_MESSAGES) {
            $e = SendRejected::invalidBatch(self::MAX_MESSAGES);

            return [$e->status, ['error' => $e->reason, 'message' => $e->getMessage()]];
        }

        // 1. Validate everything first.
        $validated = [];
        $errors = [];
        foreach ($items as $i => $item) {
            if (! is_array($item)) {
                $errors[$i] = ['error' => 'invalid_message', 'message' => 'Each message must be an object.'];

                continue;
            }
            if (array_key_exists('attachments', $item)) {
                $errors[$i] = ['error' => 'attachments_not_allowed_in_batch', 'message' => 'Attachments are only accepted on POST /v1/emails (send_email over MCP).'];

                continue;
            }

            try {
                $validated[$i] = EmailPayload::validate($item, allowAttachments: false);
            } catch (ValidationException $e) {
                $errors[$i] = [
                    'error' => 'validation_failed',
                    'message' => (string) collect($e->errors())->flatten()->first(),
                    'fields' => $e->errors(),
                ];
            } catch (SendRejected $e) {
                $errors[$i] = ['error' => $e->reason, 'message' => $e->getMessage()];
            }
        }

        if ($errors) {
            ksort($errors);

            return [422, [
                'error' => 'batch_validation_failed',
                'message' => count($errors).' of '.count($items).' messages failed validation. Nothing was sent.',
                'errors' => (object) $errors,
            ]];
        }

        // 2. Send in order, one result per message.
        $results = [];
        $abort = null;
        // A message that crashed may or may not have reached the provider:
        // never let the batch be released for a retry after one.
        $uncertain = false;

        foreach ($validated as $i => $data) {
            if ($abort !== null) {
                $results[$i] = $abort;

                continue;
            }

            try {
                $this->assertKeyMaySendFrom($key, $user, $data['from']);
                $log = $this->core->send($user, $data, channel: $channel);
                $results[$i] = ['id' => $log->id, 'message_id' => $log->ses_message_id, 'status' => $log->status];
                // Something went out: EnforceIdempotency must never release
                // this key, whatever happens later in the request.
                request()->attributes->set('idempotency.sent', true);
            } catch (SendRejected $e) {
                $results[$i] = ['error' => $e->reason, 'message' => $e->getMessage()];
                if (in_array($e->reason, self::ABORT_REASONS, true)) {
                    $abort = $results[$i];
                }
            } catch (\Throwable $e) {
                // One message's crash must not abort the batch: the messages
                // before it already went out, and an exception escaping here
                // would release the Idempotency-Key so a client retry resends
                // them. Recorded as this message's result; the rest carry on.
                report($e);
                $uncertain = true;
                $results[$i] = [
                    'error' => 'internal_error',
                    'message' => 'An internal error interrupted this message. It may or may not have been sent; check GET /v1/emails before sending it again.',
                ];
            }
        }

        ksort($results);

        // Refused whole by an account-level verdict before anything went out:
        // nothing to protect, so a retry with the same Idempotency-Key must
        // go through once the quota resets. A PARTIAL batch stays stored -
        // releasing it would resend the messages that were delivered.
        if ($abort !== null && ! $uncertain && collect($results)->every(fn ($r) => isset($r['error']))) {
            request()->attributes->set('idempotency.retryable', true);
        }

        return [200, ['data' => array_values($results)]];
    }
}
