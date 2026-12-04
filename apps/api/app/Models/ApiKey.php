<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiKey extends Model
{
    /** Can send AND read email data / manage resources through /v1. */
    public const PERMISSION_FULL = 'full_access';

    /** POST /v1/emails only - the key to embed in an app that just sends. */
    public const PERMISSION_SENDING = 'sending_access';

    public const PERMISSIONS = [self::PERMISSION_FULL, self::PERMISSION_SENDING];

    protected $fillable = [
        'user_id', 'name', 'prefix', 'hash', 'last_used_at', 'permission', 'domain_id',
    ];

    /** Restated app-side: SQLite rebuilds the table on ALTER and once dropped defaults. */
    protected $attributes = [
        'permission' => self::PERMISSION_FULL,
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The one sending domain this key is bound to, if any. withTrashed so a
     * key bound to a deleted domain still presents the name it was bound to
     * (the key itself is dead - resolveVerifiedDomain never matches a
     * trashed row).
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class)->withTrashed();
    }

    public function hasFullAccess(): bool
    {
        return $this->permission === self::PERMISSION_FULL;
    }

    /** Null expires_at means never - the behaviour every existing key has. */
    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Mint a new key. Returns [ApiKey model, plaintext] - the plaintext is
     * shown to the user exactly once and never stored. expires_at is assigned
     * directly (it stays non-fillable on purpose).
     *
     * @return array{0: self, 1: string}
     */
    public static function mint(User $user, string $name, string $permission = self::PERMISSION_FULL, ?int $domainId = null, ?int $expiresInDays = null): array
    {
        $secret = Str::random(40);
        $plaintext = 'ss_'.$secret;
        $prefix = substr($plaintext, 0, 11); // "ss_" + 8 chars, non-secret

        $key = new self([
            'name' => $name,
            'prefix' => $prefix,
            'hash' => hash('sha256', $plaintext),
            'permission' => $permission,
            'domain_id' => $domainId,
        ]);
        $key->user_id = $user->id;
        $key->expires_at = $expiresInDays ? now()->addDays($expiresInDays) : null;
        $key->save();

        return [$key, $plaintext];
    }

    public static function findByPlaintext(string $plaintext): ?self
    {
        return static::where('hash', hash('sha256', $plaintext))->first();
    }
}
