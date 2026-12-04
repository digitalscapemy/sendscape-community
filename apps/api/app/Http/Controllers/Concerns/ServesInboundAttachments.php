<?php

namespace App\Http\Controllers\Concerns;

use App\Models\InboundEmail;
use App\Services\InboundStorage;
use App\Support\InboundMime;
use Symfony\Component\HttpFoundation\Response;

/**
 * One attachment of a received email. Normally a 302 to a presigned link to
 * the attachment's own object (S3, or R2 when connected), so the bytes go
 * straight from storage to the client and never through our servers. Only a
 * message whose archive step failed (still on its raw/ landing key) has the
 * file cut from the .eml and streamed - always as a download, with nosniff.
 */
trait ServesInboundAttachments
{
    protected function attachmentResponse(InboundEmail $email, int $index): Response
    {
        abort_if($email->isDropped(), 404, 'This email was dropped, so its content was not kept.');
        abort_unless(isset(($email->attachments ?? [])[$index]), 404, 'No attachment at that index.');

        $storage = app(InboundStorage::class);

        if ($url = $storage->attachmentUrl($email, $index)) {
            return redirect()->away($url);
        }

        $raw = $storage->readRaw($email);
        abort_unless(is_string($raw), 404, 'The original message is no longer stored.');

        $attachment = InboundMime::attachment($raw, $index);
        abort_unless($attachment, 404, 'No attachment at that index.');

        return response()->streamDownload(
            fn () => print ($attachment['content']),
            self::safeDownloadName((string) $attachment['filename']),
            [
                'Content-Type' => $attachment['content_type'],
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ],
        );
    }

    /**
     * The sender picks the filename. Symfony refuses a Content-Disposition
     * name containing / or \ (and a fallback with %), which turned
     * "invoice/2026.pdf" into a 500 that made the file undownloadable.
     */
    protected static function safeDownloadName(string $name): string
    {
        $name = trim((string) preg_replace('~[/\\\\%\x00-\x1F\x7F]+~u', '_', $name), ' ._');

        return $name !== '' ? $name : 'attachment';
    }
}
