<?php

namespace App\Console\Commands;

use App\Models\Upload;
use App\Services\UploadStorage;
use Illuminate\Console\Command;

/**
 * Deletes expired uploads (object + row): attachment uploads 7 days after
 * they were filled, pending uploads nobody filled after a day. Images have
 * no expiry - they are linked from mail already sent.
 */
class PruneUploads extends Command
{
    protected $signature = 'uploads:prune';

    protected $description = 'Delete expired MCP uploads (attachments and abandoned pending uploads)';

    public function handle(UploadStorage $uploads): int
    {
        $deleted = 0;

        Upload::whereNotNull('expires_at')->where('expires_at', '<', now())
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($uploads, &$deleted) {
                foreach ($rows as $upload) {
                    $uploads->discard($upload);
                    $deleted++;
                }
            });

        $this->info("Deleted {$deleted} expired upload(s).");

        return self::SUCCESS;
    }
}
