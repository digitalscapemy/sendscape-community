<?php

namespace App\Services;

use App\Models\InboundEmail;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Where a received message's bytes live, and the presigned links that serve
 * them. Both storages use the same layout - `inbound/{ses id}/message.eml`
 * plus `inbound/{ses id}/attachments/{i}`, one object per file - so every
 * download is a direct, signed link to storage and never passes through our
 * servers:
 *
 *   s3  The default: the SES bucket itself (S3Config, superadmin >
 *       Integrations, env fallback). SES drops
 *       mail under `raw/`; the job moves it to `inbound/` (server-side copy)
 *       and adds the attachments. Downloads are AWS egress, not VPS bandwidth.
 *   r2  Optional Cloudflare R2 (R2Config, superadmin > Integrations) for zero
 *       egress fees. Nothing needs it.
 *
 * A message whose archive step failed keeps its `raw/` landing key; only then
 * is an attachment cut from the .eml and streamed (see attachmentUrl()).
 *
 * Keys are per SES message, shared by every row the message produced, so
 * deletes check for other rows first.
 */
class InboundStorage
{
    /** How long a download link works. */
    public const URL_MINUTES = 60;

    public function __construct(protected R2Config $r2, protected S3Config $s3) {}

    public function r2Available(): bool
    {
        return $this->r2->available();
    }

    /** The R2 disk. Built per call (not cached), so a superadmin key change applies in a running worker. */
    public function r2(): Filesystem
    {
        return app()->bound('inbound.r2-disk')
            ? app('inbound.r2-disk')
            : Storage::build($this->r2->diskConfig());
    }

    /** The S3 bucket SES writes to. Built per call, like r2(). */
    public function landing(): Filesystem
    {
        return app()->bound('inbound.s3-disk')
            ? app('inbound.s3-disk')
            : Storage::build($this->s3->diskConfig());
    }

    public function disk(?string $storage): Filesystem
    {
        return $storage === 'r2' ? $this->r2() : $this->landing();
    }

    public static function rawKey(string $sesId): string
    {
        return 'inbound/'.$sesId.'/message.eml';
    }

    public static function attachmentKey(string $rawKey, int $index): string
    {
        return dirname($rawKey).'/attachments/'.$index;
    }

    /** Whether the key is the archived layout (attachments stored beside it). */
    public static function isArchived(?string $key): bool
    {
        return $key !== null && str_starts_with($key, 'inbound/') && str_ends_with($key, '/message.eml');
    }

    /**
     * Archive a message: R2 when connected, otherwise the S3 bucket it landed
     * in. Writes the .eml and one object per attachment, then empties the
     * landing key. Idempotent (a redelivery overwrites the same keys).
     *
     * @param  list<array{content: string, content_type: string}>  $attachments
     * @return array{0: string, 1: string} [storage, raw key]
     */
    public function archive(string $sesId, string $landingKey, string $raw, array $attachments): array
    {
        $storage = $this->r2Available() ? 'r2' : 's3';
        $disk = $this->disk($storage);
        $key = self::rawKey($sesId);

        if ($storage === 's3') {
            // Same bucket: a server-side copy, the .eml never leaves AWS.
            $disk->delete($key);
            $disk->copy($landingKey, $key);
        } else {
            $disk->put($key, $raw, ['ContentType' => 'message/rfc822']);
        }

        foreach ($attachments as $i => $attachment) {
            $disk->put(self::attachmentKey($key, $i), $attachment['content'], ['ContentType' => $attachment['content_type']]);
        }

        $this->landing()->delete($landingKey);

        return [$storage, $key];
    }

    /** A signed link to the original .eml, or null when nothing is stored. */
    public function rawUrl(InboundEmail $email): ?string
    {
        if (! $email->storage_key) {
            return null;
        }

        return $this->signed($email->storage, $email->storage_key, "received-{$email->id}.eml", 'message/rfc822');
    }

    /**
     * A signed link to one attachment, or null when it cannot be linked
     * directly (no content kept, or a message left un-archived on its
     * landing key - the attachment endpoint then cuts it from the .eml).
     */
    public function attachmentUrl(InboundEmail $email, int $index): ?string
    {
        $meta = ($email->attachments ?? [])[$index] ?? null;

        if (! $meta || ! self::isArchived($email->storage_key)) {
            return null;
        }

        return $this->signed(
            $email->storage,
            self::attachmentKey($email->storage_key, $index),
            $meta['filename'] ?: "attachment-{$index}",
            $meta['content_type'] ?: 'application/octet-stream',
        );
    }

    /** The fallback: read the .eml (to cut one attachment out of it). */
    public function readRaw(InboundEmail $email): ?string
    {
        if (! $email->storage_key) {
            return null;
        }

        return rescue(fn () => $this->disk($email->storage)->get($email->storage_key), null, false);
    }

    /**
     * Delete a message's objects unless another row still points at them.
     * Best effort - storage hiccups never break pruning or a purge.
     */
    public function forget(?string $storage, ?string $key, ?int $exceptUserId = null): void
    {
        if (! $key) {
            return;
        }

        $stillUsed = InboundEmail::where('storage_key', $key)
            ->when($exceptUserId, fn ($q) => $q->where('user_id', '!=', $exceptUserId))
            ->exists();

        if ($stillUsed) {
            return;
        }

        try {
            $disk = $this->disk($storage);
            self::isArchived($key)
                ? $disk->deleteDirectory(dirname($key))
                : $disk->delete($key);
        } catch (\Throwable $e) {
            Log::warning('inbound: object delete failed', ['storage' => $storage, 'key' => $key, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Presigned GET with the download filename and type baked in, so the
     * browser saves it under its real name instead of rendering it on the
     * storage host.
     */
    protected function signed(?string $storage, string $key, string $filename, string $contentType): ?string
    {
        $safe = str_replace(['"', '\\', "\r", "\n"], '', $filename);

        try {
            return $this->disk($storage)->temporaryUrl($key, now()->addMinutes(self::URL_MINUTES), [
                'ResponseContentDisposition' => 'attachment; filename="'.$safe.'"; filename*=UTF-8\'\''.rawurlencode($filename),
                'ResponseContentType' => $contentType,
            ]);
        } catch (\Throwable $e) {
            Log::warning('inbound: could not sign a download URL', ['storage' => $storage, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
