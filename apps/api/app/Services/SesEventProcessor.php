<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\SendLog;
use App\Models\SendLogEvent;
use App\Support\ProviderText;
use Illuminate\Support\Facades\Log;

/**
 * One SES message from SNS -> the send log. Two families of record arrive
 * on the same topic: identity feedback notifications (`notificationType`:
 * Bounce, Complaint, Delivery) and configuration-set event publishing
 * (`eventType`: those three plus Send, Reject, DeliveryDelay, Open, Click).
 * During the transition both arrive for the same delivery; every handler is
 * idempotent (status guards, send_log_events dedupe, webhook dedupe keys).
 */
class SesEventProcessor
{
    public function __construct(protected SuppressionService $suppression, protected WebhookDispatcher $webhooks) {}

    /** @param  array<string, mixed>  $message  The decoded SNS Message. */
    public function handle(array $message): void
    {
        $type = $message['notificationType'] ?? $message['eventType'] ?? null;
        $messageId = $message['mail']['messageId'] ?? null;

        switch ($type) {
            case 'Bounce':
                $bounce = $message['bounce'] ?? [];
                foreach ($bounce['bouncedRecipients'] ?? [] as $r) {
                    $this->suppression->record($r['emailAddress'], 'bounce', $messageId, ProviderText::scrub($r['diagnosticCode'] ?? null), [
                        'type' => $bounce['bounceType'] ?? null,
                        'subtype' => $bounce['bounceSubType'] ?? null,
                        'timestamp' => $bounce['timestamp'] ?? null,
                    ]);
                }
                break;

            case 'Complaint':
                $complaint = $message['complaint'] ?? [];
                foreach ($complaint['complainedRecipients'] ?? [] as $r) {
                    $this->suppression->record($r['emailAddress'], 'complaint', $messageId, $complaint['complaintFeedbackType'] ?? null, [
                        'feedback_type' => $complaint['complaintFeedbackType'] ?? null,
                        'timestamp' => $complaint['timestamp'] ?? null,
                    ]);
                }
                break;

            case 'Delivery':
                $delivery = $message['delivery'] ?? [];
                $this->suppression->markDelivered($messageId, [
                    'timestamp' => $delivery['timestamp'] ?? null,
                    'smtp_response' => ProviderText::scrub($delivery['smtpResponse'] ?? null),
                    'recipients' => $delivery['recipients'] ?? [],
                ]);
                break;

            case 'DeliveryDelay':
                $delay = $message['deliveryDelay'] ?? [];
                $this->suppression->markDelayed($messageId, [
                    'type' => $delay['delayType'] ?? null,
                    'timestamp' => $delay['timestamp'] ?? null,
                    'expires_at' => $delay['expirationTime'] ?? null,
                    'recipients' => array_map(fn (array $r) => [
                        'address' => (string) ($r['emailAddress'] ?? ''),
                        'status' => $r['status'] ?? null,
                        'diagnostic_code' => ProviderText::scrub($r['diagnosticCode'] ?? null),
                    ], array_values($delay['delayedRecipients'] ?? [])),
                ]);
                break;

            case 'Open':
                $this->engagement($messageId, 'opened', $message['open'] ?? []);
                break;

            case 'Click':
                $this->engagement($messageId, 'clicked', $message['click'] ?? []);
                break;

            case 'Reject':
                $this->reject($messageId, (string) ($message['reject']['reason'] ?? 'Bad content'));
                break;

            case 'Send':
                // logSend() already wrote the accepted row when SES answered.
                break;

            default:
                Log::info('Unhandled SES event', ['type' => $type]);
        }
    }

    /**
     * Open/Click: a timeline row per distinct event, counters and the
     * webhook gated on the insert so SNS redelivery never double-counts.
     *
     * @param  array<string, mixed>  $event  The SES open/click object.
     */
    protected function engagement(?string $messageId, string $type, array $event): void
    {
        if (! $messageId) {
            return;
        }

        $timestamp = $event['timestamp'] ?? now()->toIso8601String();
        $detail = array_filter([
            'link' => $type === 'clicked' ? ($event['link'] ?? null) : null,
            'ip' => $event['ipAddress'] ?? null,
            'user_agent' => $event['userAgent'] ?? null,
            'timestamp' => $timestamp,
        ], fn ($v) => $v !== null);
        // Present even when SES did not say: consumers branch on it.
        $detail['bot'] = isset($event['isBotEvent']) ? $event['isBotEvent'] === 'Likely' : null;

        $dedupe = implode('|', [$timestamp, $detail['ip'] ?? '', $detail['link'] ?? '']);
        [$countColumn, $atColumn, $payloadKey] = $type === 'opened'
            ? ['open_count', 'opened_at', 'open']
            : ['click_count', 'clicked_at', 'click'];

        foreach (SendLog::where('ses_message_id', $messageId)->get() as $log) {
            if (! SendLogEvent::record($log, $type, $dedupe, null, $detail, $timestamp)) {
                continue;
            }

            $log->increment($countColumn);
            if (! $log->{$atColumn}) {
                $log->forceFill([$atColumn => SendLogEvent::at($timestamp)])->save();
            }

            if ($log->user) {
                $this->webhooks->emit("email.{$type}", $log->user, $log->fresh()->presentPublic() + [$payloadKey => $detail], "email.{$type}:{$log->id}:".sha1($dedupe));
                $this->automationEvent($log, $type, $detail);
            }
        }
    }

    /**
     * Built-in automation triggers: sendscape:email.opened / .clicked for the
     * contact the message went to, except mail an automation sent. A no-op
     * unless an automation listens.
     */
    protected function automationEvent(SendLog $log, string $type, array $detail): void
    {
        // Never for mail an automation sent: an automation triggered by
        // opens would otherwise feed itself (an auto-open from a mail
        // privacy proxy -> another email -> another auto-open...). The
        // customer webhook above still fires.
        $contact = Contact::where('user_id', $log->user_id)
            ->where('email', Contact::normalizeEmail((string) $log->to_address))
            ->first();

        $event = "sendscape:email.{$type}";
        $payload = array_filter([
            'email_id' => $log->id,
            'subject' => $log->subject,
            'link' => $detail['link'] ?? null,
            'bot' => $detail['bot'] ?? null,
        ], fn ($v) => $v !== null);

        if ($log->channel === 'automation') {
            // Automation mail: only end a "wait until opened/clicked" step
            // already parked for it; never enrol a new run (no self-feeding).
            $engine = app(AutomationEngine::class);
            if ($contact && $log->user && $engine->isAwaited($log->user, $event, $contact)) {
                try {
                    $engine->ingest($log->user, $event, $contact, $payload, 'system', enrol: false);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return;
        }

        app(EventIngress::class)->emitBuiltIn($log->user, $event, $contact, $payload);
    }

    /**
     * Reject: SES accepted the request, then found a virus and dropped the
     * message. It never reached anyone, so it is a failure - but the quota is
     * not refunded: SES did the work, and the content was the sender's.
     */
    protected function reject(?string $messageId, string $reason): void
    {
        if (! $messageId) {
            return;
        }

        $logs = SendLog::where('ses_message_id', $messageId)->whereIn('status', ['accepted', 'delayed'])->get();

        foreach ($logs as $log) {
            $log->update(['status' => 'failed', 'error' => 'content_rejected: '.$reason]);
            SendLogEvent::record($log, 'rejected', 'reject', null, ['reason' => $reason]);

            if ($log->user) {
                $this->webhooks->emit('email.failed', $log->user, $log->presentPublic(), "email.failed:{$log->id}");
            }
        }
    }
}
