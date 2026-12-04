<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file put on Sendscape for a send (see the uploads migration). Written
 * only through App\Services\UploadStorage.
 */
class Upload extends Model
{
    use HasUlids;

    public const KINDS = ['attachment', 'image'];

    /** Only these become public images. No SVG: it can carry script. */
    public const PUBLIC_IMAGE_TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['storage', 'storage_key', 'token', 'user_id'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'declared_size' => 'integer',
            'token_expires_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function publicUrl(): ?string
    {
        if (! $this->public_key || ! $this->isReady()) {
            return null;
        }

        $ext = self::PUBLIC_IMAGE_TYPES[$this->content_type] ?? 'bin';

        return rtrim((string) config('app.url'), '/').'/i/'.$this->public_key.'.'.$ext;
    }

    public function browserUploadUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/upload/'.$this->token;
    }

    /** Where the in-chat upload box (show_upload_box) POSTs the file. */
    public function directUploadUrl(): string
    {
        return $this->browserUploadUrl().'/direct';
    }
}
