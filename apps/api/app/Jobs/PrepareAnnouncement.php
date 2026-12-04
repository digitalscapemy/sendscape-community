<?php

namespace App\Jobs;

use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Snapshot the announcement's audience, then hand off to the chunked sender.
 * Idempotent: the unique (announcement_id, user_id) index makes a retried
 * snapshot a no-op for rows that already exist. Direct twin of
 * PrepareBroadcast, over users rather than contacts.
 */
class PrepareAnnouncement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $announcementId) {}

    public function handle(): void
    {
        $announcement = Announcement::find($this->announcementId);

        if (! $announcement || $announcement->status !== 'sending') {
            return;
        }

        $now = now();

        Announcement::audienceQuery()
            ->select('users.id')
            ->chunkById(500, function ($users) use ($announcement, $now) {
                AnnouncementRecipient::insertOrIgnore(
                    $users->map(fn ($u) => [
                        'announcement_id' => $announcement->id,
                        'user_id' => $u->id,
                        'status' => 'pending',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all(),
                );
            });

        $announcement->forceFill([
            'total_recipients' => $announcement->recipients()->count(),
        ])->save();

        SendAnnouncementChunk::dispatch($announcement->id);
    }

    public function failed(?\Throwable $e): void
    {
        // Nothing may stick in `sending` forever with no worker progress.
        Announcement::whereKey($this->announcementId)->where('status', 'sending')->update([
            'status' => 'failed',
            'error' => 'Could not prepare the audience: '.($e?->getMessage() ?? 'unknown error'),
        ]);

        Log::error('PrepareAnnouncement failed', [
            'announcement' => $this->announcementId,
            'error' => $e?->getMessage(),
        ]);
    }
}
