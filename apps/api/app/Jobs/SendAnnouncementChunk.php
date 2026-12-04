<?php

namespace App\Jobs;

use App\Mail\Announcement as AnnouncementMail;
use App\Models\Announcement;
use App\Services\PlatformMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Send one chunk of an announcement, then self-chain until no pending
 * recipients remain. Each row is updated immediately after its send, so a
 * retried job only ever touches rows still `pending` - no double sends.
 *
 * Every send goes through PlatformMailer, so a user who unsubscribes midway
 * through a long run is dropped by the preference gate on their own row
 * without the audience being re-snapshotted.
 */
class SendAnnouncementChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $announcementId) {}

    public function handle(PlatformMailer $mailer): void
    {
        $announcement = Announcement::find($this->announcementId);

        if (! $announcement || $announcement->status !== 'sending') {
            return;
        }

        $recipients = $announcement->recipients()
            ->with('user')
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit((int) config('marketing.chunk_size', 200))
            ->get();

        if ($recipients->isEmpty()) {
            $this->finalize($announcement);

            return;
        }

        $delayMs = (int) config('marketing.send_delay_ms', 100);

        foreach ($recipients as $recipient) {
            $user = $recipient->user;

            if (! $user) {
                $recipient->update(['status' => 'skipped']);

                continue;
            }

            // PlatformMailer returns false when the user has since opted out,
            // is a purged tombstone, or already received this announcement.
            $queued = $mailer->send(
                $user,
                'news.announcement',
                new AnnouncementMail($announcement, $user),
                'announcement:'.$announcement->id,
            );

            $recipient->update(['status' => $queued ? 'sent' : 'skipped']);

            usleep($delayMs * 1000);
        }

        // More to do - chain rather than loop, so one job never runs long.
        self::dispatch($announcement->id);
    }

    protected function finalize(Announcement $announcement): void
    {
        $sent = $announcement->recipients()->where('status', 'sent')->count();

        $announcement->forceFill([
            'status' => 'sent',
            'sent_count' => $sent,
            'sent_at' => now(),
        ])->save();
    }

    public function failed(?\Throwable $e): void
    {
        Announcement::whereKey($this->announcementId)->where('status', 'sending')->update([
            'status' => 'failed',
            'error' => 'Sending stopped unexpectedly: '.($e?->getMessage() ?? 'unknown error'),
        ]);

        Log::error('SendAnnouncementChunk failed', [
            'announcement' => $this->announcementId,
            'error' => $e?->getMessage(),
        ]);
    }
}
