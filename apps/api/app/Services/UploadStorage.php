<?php

namespace App\Services;

use App\Exceptions\SendRejected;
use App\Mcp\ToolException;
use App\Models\Upload;
use App\Models\User;
use App\Support\EmailPayload;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Files put on Sendscape so an AI assistant can send them. In ChatGPT and
 * Claude a file dropped into the chat never reaches an MCP tool as bytes, so
 * an upload is created first and then filled one of three ways:
 *
 *   put      a presigned PUT straight to storage (agents with a shell:
 *            Claude Code, Claude's code execution, Cursor)
 *   browser  the person opens /upload/{token} and picks the file
 *   url      the server downloads it (ChatGPT's file download_url, or any
 *            public https URL) through AttachmentFetcher's SSRF guard
 *
 * Uploads exist only to be attached to an email: they attach by upload_id
 * (inline with content_id + <img src="cid:...">) and are pruned
 * ATTACHMENT_TTL_DAYS after they arrive. This is not file storage - no
 * permanent hosting, no plan to buy. An account holds at most HOLD_LIMIT_MB
 * of live attachments; past that new uploads are refused until older ones
 * expire. R2 when connected, else the S3 bucket.
 *
 * Rows of kind "image" are legacy (permanent /i/ links made before uploads
 * became attachments-only): still served, never created, not counted.
 */
class UploadStorage
{
    public const MAX_BYTES = SendCore::MAX_ATTACHMENT_TOTAL_BYTES;

    /** How long the browser page works. */
    public const UPLOAD_WINDOW_MINUTES = 60;

    /**
     * How long a presigned PUT works - capped tighter than the page. A PUT
     * link stays valid after the upload is ready (S3 cannot revoke one), so
     * the window an overwrite could happen in is kept short; bytesFor()
     * refuses any object that no longer matches what finalize() recorded.
     */
    public const PUT_WINDOW_MINUTES = 15;

    /** A ready attachment upload is kept this long, then pruned. */
    public const ATTACHMENT_TTL_DAYS = 7;

    /** Live (not yet expired) attachments an account may hold, in MB. */
    public const HOLD_LIMIT_MB = 100;

    /** Uploads created per account per hour (each one may hold 10 MB). */
    public const PER_HOUR = 200;

    public function __construct(protected R2Config $r2, protected S3Config $s3) {}

    public function storageName(): string
    {
        return $this->r2->available() ? 'r2' : 's3';
    }

    public function disk(?string $storage = null): Filesystem
    {
        if (app()->bound('uploads.disk')) {
            return app('uploads.disk');
        }

        return Storage::build(($storage ?? $this->storageName()) === 'r2' ? $this->r2->diskConfig() : $this->s3->diskConfig());
    }

    /**
     * A pending upload. Nothing is stored yet.
     *
     * @throws ToolException
     */
    public function create(User $account, string $filename, ?string $contentType = null, ?int $size = null, string $source = 'put'): Upload
    {
        $filename = $this->cleanFilename($filename);
        $this->assertFilenameAllowed($filename);
        if ($size !== null && ($size < 1 || $size > self::MAX_BYTES)) {
            throw new ToolException('The file must be between 1 byte and '.(self::MAX_BYTES / 1024 / 1024).' MB.');
        }
        $this->assertStorageQuota($account, $size ?? 1);

        $recent = Upload::where('user_id', $account->id)->where('created_at', '>=', now()->subHour())->count();
        if ($recent >= self::PER_HOUR) {
            throw new ToolException('Too many uploads in the last hour. Try again later.');
        }

        $id = (string) Str::ulid();

        return Upload::create([
            'id' => $id,
            'user_id' => $account->id,
            'kind' => 'attachment',
            'status' => 'pending',
            'storage' => $this->storageName(),
            'storage_key' => 'uploads/'.$account->id.'/'.strtolower($id),
            'token' => Str::random(48),
            'token_expires_at' => now()->addMinutes(self::UPLOAD_WINDOW_MINUTES),
            'filename' => $filename,
            'content_type' => $contentType ? strtolower(trim($contentType)) : null,
            'declared_size' => $size,
            'source' => $source,
            // A pending upload nobody fills is pruned after a day.
            'expires_at' => now()->addDay(),
        ]);
    }

    /**
     * Presigned PUT (url + headers the client must send), or null when the
     * disk cannot sign uploads - the browser page still works then.
     *
     * @return array{url: string, headers: array<string, mixed>}|null
     */
    public function presignPut(Upload $upload): ?array
    {
        try {
            // Content-Length cannot be signed into a SigV4 presigned URL (the
            // SDK excludes it), so size is enforced on read instead.
            $options = ['ContentType' => $upload->content_type ?: 'application/octet-stream'];
            $expires = now()->addMinutes(self::PUT_WINDOW_MINUTES);
            if ($upload->token_expires_at && $upload->token_expires_at->lt($expires)) {
                $expires = $upload->token_expires_at;
            }
            $signed = $this->disk($upload->storage)->temporaryUploadUrl($upload->storage_key, $expires, $options);

            return ['url' => $signed['url'], 'headers' => $this->flattenHeaders($signed['headers'] ?? [])];
        } catch (\Throwable $e) {
            Log::warning('uploads: could not sign a PUT URL', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** Store bytes directly (browser page, URL fetch), then finalize. */
    public function putBytes(Upload $upload, string $bytes): Upload
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new ToolException('The file must be between 1 byte and '.(self::MAX_BYTES / 1024 / 1024).' MB.');
        }

        $this->disk($upload->storage)->put($upload->storage_key, $bytes, ['ContentType' => $upload->content_type ?: 'application/octet-stream']);

        return $this->finalize($upload, $bytes);
    }

    /**
     * Check what landed and mark it ready. Idempotent; a pending upload whose
     * object is not there yet stays pending. Refuses (and deletes) anything
     * over the size cap or a blocked type.
     *
     * @throws ToolException
     */
    public function finalize(Upload $upload, ?string $bytes = null): Upload
    {
        if ($upload->isReady()) {
            return $upload;
        }

        $disk = $this->disk($upload->storage);

        if ($bytes === null) {
            if (! $disk->exists($upload->storage_key)) {
                return $upload;
            }
            if ($disk->size($upload->storage_key) > self::MAX_BYTES) {
                $this->discard($upload);
                throw new ToolException('The file is larger than '.(self::MAX_BYTES / 1024 / 1024).' MB and was removed.');
            }
            $bytes = (string) $disk->get($upload->storage_key);
        }

        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            $this->discard($upload);
            throw new ToolException('The file is empty or larger than '.(self::MAX_BYTES / 1024 / 1024).' MB and was removed.');
        }

        // Trust the bytes, not the name or the declared type.
        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        if ($this->looksExecutable($sniffed)) {
            $this->discard($upload);
            throw new ToolException('Executables and scripts are not allowed.');
        }

        $attributes = [
            'status' => 'ready',
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'content_type' => $this->pickType($upload->content_type, $sniffed),
            'kind' => 'attachment',
            'expires_at' => now()->addDays(self::ATTACHMENT_TTL_DAYS),
        ];

        try {
            $this->assertStorageQuota($upload->user, strlen($bytes), $upload->id);
        } catch (ToolException $e) {
            $this->discard($upload);
            throw $e;
        }

        $upload->forceFill($attributes)->save();

        return $upload;
    }

    /** Bytes this account holds now: ready attachments that have not expired. */
    public function usedBytes(User $account, ?string $exceptId = null): int
    {
        return (int) Upload::where('user_id', $account->id)
            ->where('kind', 'attachment')
            ->where('status', 'ready')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->sum('size');
    }

    public function limitBytes(): int
    {
        return self::HOLD_LIMIT_MB * 1024 * 1024;
    }

    /** What the dashboard shows. */
    public function usage(User $account): array
    {
        $used = $this->usedBytes($account);
        $limit = $this->limitBytes();

        return [
            'used_bytes' => $used,
            'limit_bytes' => $limit,
            'limit_mb' => self::HOLD_LIMIT_MB,
            'over_limit' => $used > $limit,
        ];
    }

    /** Bytes of a ready upload of this account - the send path's resolver. */
    public function bytesFor(User $account, string $uploadId, string $filename): array
    {
        $upload = Upload::where('id', $uploadId)->where('user_id', $account->id)->first();

        if ($upload && ! $upload->isReady()) {
            $upload = rescue(fn () => $this->finalize($upload), $upload, false);
        }

        if (! $upload || ! $upload->isReady() || $upload->isExpired()) {
            throw SendRejected::invalidAttachment($filename, 'upload_id is unknown, not uploaded yet, or expired - check it with get_upload');
        }

        $disk = $this->disk($upload->storage);

        // The object must still be exactly what finalize() checked: a
        // presigned PUT can overwrite it after the upload went ready (up to
        // S3's 5 GB), and reading that whole would exhaust the worker. Size
        // is a cheap HEAD, checked BEFORE the bytes are pulled.
        $size = rescue(fn () => $disk->size($upload->storage_key), null, false);
        if (! is_int($size)) {
            // Unreadable right now (missing object, storage hiccup): refuse
            // this send but keep the upload - a retry may work.
            throw SendRejected::attachmentFetchFailed($filename, 'the uploaded file could not be read.');
        }
        if ($size < 1 || $size > self::MAX_BYTES || ($upload->size !== null && $size !== (int) $upload->size)) {
            $this->refuseChanged($upload, $size);
            throw SendRejected::attachmentFetchFailed($filename, 'the uploaded file changed after it was uploaded. Upload it again.');
        }

        // Bounded read: the object can still be swapped between the HEAD and
        // the GET, so never pull more than one byte past the cap.
        $bytes = rescue(function () use ($disk, $upload) {
            $stream = $disk->readStream($upload->storage_key);
            if (! is_resource($stream)) {
                return null;
            }
            try {
                return stream_get_contents($stream, self::MAX_BYTES + 1);
            } finally {
                fclose($stream);
            }
        }, null, false);
        if (! is_string($bytes) || $bytes === '') {
            throw SendRejected::attachmentFetchFailed($filename, 'the uploaded file could not be read.');
        }

        if (strlen($bytes) !== $size || ($upload->sha256 && ! hash_equals((string) $upload->sha256, hash('sha256', $bytes)))) {
            $this->refuseChanged($upload, strlen($bytes));
            throw SendRejected::attachmentFetchFailed($filename, 'the uploaded file changed after it was uploaded. Upload it again.');
        }

        return [$bytes, $upload->content_type];
    }

    /** An object that no longer matches its row is never sent; it goes. */
    protected function refuseChanged(Upload $upload, ?int $actualSize): void
    {
        Log::warning('uploads: object changed after finalize - discarded', [
            'upload' => $upload->id,
            'recorded_size' => $upload->size,
            'actual_size' => $actualSize,
        ]);

        $this->discard($upload);
    }

    /** Delete the object and the row. Best effort on the object. */
    public function discard(Upload $upload): void
    {
        try {
            $this->disk($upload->storage)->delete($upload->storage_key);
        } catch (\Throwable $e) {
            Log::warning('uploads: object delete failed', ['key' => $upload->storage_key, 'error' => $e->getMessage()]);
        }

        $upload->delete();
    }

    /** What a tool returns for an upload, with the account's storage after it. */
    public function present(Upload $upload): array
    {
        return [
            'upload_id' => $upload->id,
            'kind' => $upload->kind,
            'status' => $upload->status,
            'filename' => $upload->filename,
            'content_type' => $upload->content_type,
            'size' => $upload->size,
            'public_url' => $upload->publicUrl(),
            'expires_at' => $upload->expires_at?->toIso8601String(),
            'storage' => $upload->user ? $this->forTool($upload->user) : null,
        ];
    }

    /**
     * The attachment allowance the MCP tools show, in MB so an assistant can
     * compare it with a file's size before uploading.
     */
    public function forTool(User $account): array
    {
        $used = $this->usedBytes($account);
        $limit = $this->limitBytes();
        $mb = fn (int $bytes) => round($bytes / 1024 / 1024, 2);

        return [
            'used_mb' => $mb($used),
            'limit_mb' => self::HOLD_LIMIT_MB,
            'available_mb' => $mb(max(0, $limit - $used)),
            'full' => $used >= $limit,
            'note' => 'Uploads are email attachments only and are deleted '.self::ATTACHMENT_TTL_DAYS.' days after upload; space frees up as they expire.',
        ];
    }

    public function cleanFilename(string $filename): string
    {
        $filename = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '', $filename));

        return mb_substr($filename !== '' ? $filename : 'file', 0, 255);
    }

    /** @throws ToolException */
    protected function assertFilenameAllowed(string $filename): void
    {
        $extension = strtolower(pathinfo(rtrim($filename, '.'), PATHINFO_EXTENSION));
        if (in_array($extension, EmailPayload::BLOCKED_EXTENSIONS, true)) {
            throw new ToolException("{$filename}: executables and scripts are not allowed.");
        }
    }

    /**
     * Refuse an upload that would take the account past HOLD_LIMIT_MB.
     *
     * @throws ToolException
     */
    protected function assertStorageQuota(User $account, int $adding, ?string $exceptId = null): void
    {
        $used = $this->usedBytes($account, $exceptId);
        $limit = $this->limitBytes();

        if ($used + $adding > $limit) {
            $mb = fn (int $bytes) => number_format($bytes / 1024 / 1024, 1);

            throw new ToolException('Attachment space is full: '.$mb($used).' MB of '.self::HOLD_LIMIT_MB.' MB held. Uploads are deleted '.self::ATTACHMENT_TTL_DAYS.' days after upload - wait for older ones to expire, or attach this file by a public https URL (attachments[].path) instead.');
        }
    }

    protected function looksExecutable(string $mime): bool
    {
        return in_array($mime, [
            'application/x-dosexec', 'application/x-msdownload', 'application/x-executable',
            'application/x-sharedlib', 'application/x-mach-binary', 'application/x-elf',
            'application/vnd.microsoft.portable-executable', 'text/x-shellscript',
            'application/java-archive', 'application/vnd.android.package-archive',
        ], true);
    }

    protected function pickType(?string $declared, string $sniffed): ?string
    {
        // A declared type is kept when it is well-formed (finfo calls a CSV
        // text/plain), unless the bytes are an image the name disagrees with.
        if ($declared && preg_match('#^[\w.+-]+/[\w.+-]+$#', $declared) && strlen($declared) <= 78
            && ! (str_starts_with($sniffed, 'image/') && ! str_starts_with($declared, 'image/'))) {
            return $declared;
        }

        return $sniffed !== 'application/octet-stream' ? $sniffed : null;
    }

    /** @return array<string, string> */
    protected function flattenHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'host') {
                continue;
            }
            $out[$name] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return $out;
    }
}
