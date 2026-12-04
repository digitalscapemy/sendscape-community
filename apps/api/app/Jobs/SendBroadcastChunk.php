<?php

namespace App\Jobs;

use App\Contracts\QuotaPolicy;
use App\Exceptions\RegionBusy;
use App\Exceptions\SendRejected;
use App\Mail\BroadcastFinished;
use App\Models\Broadcast;
use App\Models\QuotaCounter;
use App\Services\PlatformMailer;
use App\Services\SendCore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Send one chunk of a broadcast, then self-chain until no pending recipients
 * remain. Each recipient row is updated immediately after its send, so a
 * retried job only ever touches rows still `pending` - no double sends.
 * Pacing = usleep between sends; the single queue worker serializes
 * broadcasts globally, keeping the SES send rate deterministic.
 */
class SendBroadcastChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $broadcastId) {}

    public function handle(SendCore $core): void
    {
        $broadcast = Broadcast::with('domain')->find($this->broadcastId);
        if (! $broadcast || $broadcast->status !== 'sending' || ! $broadcast->domain) {
            return;
        }

        // The domain was transferred to another account mid-send (superadmin
        // DomainManager::transfer()). Never send from a domain the sender no
        // longer owns - stop the whole broadcast like the kill-switch verdicts.
        if ($broadcast->domain->user_id !== $broadcast->user_id) {
            $broadcast->recipients()->where('status', 'pending')->update([
                'status' => 'skipped', 'error' => 'domain_not_owned',
            ]);
            $this->finalize($broadcast->fresh(), 'Sending stopped: the sending domain no longer belongs to this account.', forceFailed: true);

            return;
        }

        $user = $broadcast->user;
        $recipients = $broadcast->recipients()
            ->with('contact')
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit((int) config('marketing.chunk_size', 200))
            ->get();

        if ($recipients->isEmpty()) {
            $this->finalize($broadcast);

            return;
        }

        $delayMs = (int) config('marketing.send_delay_ms', 100);
        $quota = app(QuotaPolicy::class);
        $freeTier = $quota->brandsMarketingMail($user);
        $sendCap = $quota->marketingSendCap($user);
        $frontend = rtrim(config('app.frontend_url'), '/');
        $apiBase = rtrim(config('app.url'), '/');

        foreach ($recipients as $recipient) {
            $contact = $recipient->contact;

            // Unsubscribed since the snapshot (or contact deleted) => skip.
            if (! $contact || ! $contact->isSubscribed()) {
                $recipient->update(['status' => 'skipped', 'error' => 'unsubscribed']);

                continue;
            }

            // Free-tier monthly send cap - checked per send so a mid-broadcast
            // cap hit stops cleanly with the remainder skipped.
            if ($sendCap !== null && QuotaCounter::currentMarketingMonthCount($user) >= $sendCap) {
                $broadcast->recipients()->where('status', 'pending')->update([
                    'status' => 'skipped', 'error' => 'free plan monthly send cap reached',
                ]);
                $this->finalize($broadcast->fresh(), 'Free plan monthly broadcast cap reached. Upgrade to continue.');

                return;
            }

            $unsubscribeUrl = "{$frontend}/unsubscribe/{$contact->unsubscribe_token}";

            try {
                // Merge tags per recipient ({{first_name|there}} ...) - pure,
                // and before the send, so a retry renders identically.
                $rendered = $broadcast->renderFor($contact, $unsubscribeUrl, $freeTier);

                $log = $core->sendBroadcast($user, $broadcast->domain, [
                    'from' => $broadcast->from_address,
                    'from_name' => $broadcast->from_name,
                    'to' => $recipient->email,
                    'subject' => $rendered['subject'],
                    'html' => $rendered['html'],
                    'reply_to' => $broadcast->reply_to,
                    'headers' => [
                        'List-Unsubscribe' => "<{$apiBase}/api/unsubscribe/{$contact->unsubscribe_token}/one-click>",
                        'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                    ],
                ], 'broadcast', yieldWhenBusy: true);

                $recipient->update(['status' => 'sent', 'send_log_id' => $log->id]);
                if ($sendCap !== null) {
                    QuotaCounter::incrementMarketingFor($user);
                }
            } catch (RegionBusy $e) {
                // The region is at its SES limit (superadmin > Regions). This
                // recipient stays pending; the chain resumes once there is
                // room. Not a failure - nothing is logged against the send.
                // touch(): proves to broadcasts:reap a worker is still on it
                // (a full 24h quota can hold a broadcast for hours).
                $broadcast->touch();
                static::dispatch($this->broadcastId)->delay($e->retryAfter());

                return;
            } catch (SendRejected $e) {
                if (in_array($e->reason, ['account_paused', 'tenant_paused', 'sending_unavailable', 'domain_not_verified'], true)) {
                    // The kill-switch class of verdicts applies to the whole
                    // broadcast - stop, mark it failed, skip the remainder.
                    $recipient->update(['status' => 'skipped', 'error' => $e->reason]);
                    $broadcast->recipients()->where('status', 'pending')->update([
                        'status' => 'skipped', 'error' => $e->reason,
                    ]);
                    $this->finalize($broadcast->fresh(), "Sending stopped: {$e->getMessage()}", forceFailed: true);

                    return;
                }

                if ($e->reason === 'provider_error') {
                    // Provider refused this one message - a real failure,
                    // but not a reason to stop the rest of the list.
                    $recipient->update(['status' => 'failed', 'error' => $e->reason]);

                    continue;
                }

                // recipient_suppressed (or other per-recipient refusal): skip, continue.
                $recipient->update(['status' => 'skipped', 'error' => $e->reason]);
            } catch (\Throwable $e) {
                // Unexpected (not a SendRejected): the raw text is internal -
                // customers see the recipient error column, so keep it generic.
                $recipient->update(['status' => 'failed', 'error' => 'internal_error']);
                Log::warning('Broadcast recipient failed', ['broadcast' => $broadcast->id, 'error' => $e->getMessage()]);
            }

            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }

        static::dispatch($this->broadcastId);
    }

    protected function finalize(Broadcast $broadcast, ?string $error = null, bool $forceFailed = false): void
    {
        $sent = $broadcast->recipients()->where('status', 'sent')->count();

        $broadcast->forceFill([
            'status' => ($forceFailed || $sent === 0) ? 'failed' : 'sent',
            'sent_count' => $sent,
            'failed_count' => $broadcast->recipients()->where('status', 'failed')->count(),
            'skipped_count' => $broadcast->recipients()->where('status', 'skipped')->count(),
            'error' => $error,
            'sent_at' => now(),
        ])->save();

        // A broadcast can run for a long time; the sender is rarely still
        // watching the page. Deduped on the broadcast id, so the retry paths
        // above cannot mail twice for one send.
        if ($broadcast->user) {
            app(PlatformMailer::class)->send(
                $broadcast->user,
                'broadcast.finished',
                new BroadcastFinished($broadcast, $sent, $broadcast->failed_count),
                'broadcast:'.$broadcast->id,
            );
        }
    }

    public function failed(?\Throwable $e): void
    {
        Broadcast::whereKey($this->broadcastId)->where('status', 'sending')->update([
            'status' => 'failed',
            // Customer-visible; the exception text stays in the log below.
            'error' => 'Sending stopped unexpectedly. Contact support if it keeps happening.',
        ]);
        Log::error('SendBroadcastChunk failed', ['broadcast' => $this->broadcastId, 'error' => $e?->getMessage()]);
    }
}
