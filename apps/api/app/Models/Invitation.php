<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A pending seat.
 *
 * The row is DELETED on accept, revoke and decline, which is what lets a plain
 * composite unique index (account, email) be correct and keeps "pending" as
 * simply "the row exists". The audit trail of an accepted invite lives on the
 * resulting membership.
 */
class Invitation extends Model
{
    /** Seven days, the same rhythm as the billing grace period. */
    public const TTL_DAYS = 7;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_user_id');
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    public function hasExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Mint an invitation. Returns [model, plaintext token].
     *
     * Same contract as ApiKey::mint: only the hash is stored, and the
     * plaintext exists solely inside the emailed link.
     *
     * @return array{0: self, 1: string}
     */
    public static function mint(User $account, string $email, string $role, ?User $invitedBy = null): array
    {
        $plaintext = Str::random(48);

        $invitation = new self;
        $invitation->forceFill([
            'account_user_id' => $account->id,
            'invited_by_id' => $invitedBy?->id,
            'email' => static::normalizeEmail($email),
            'role' => $role,
            'token_hash' => hash('sha256', $plaintext),
            'expires_at' => now()->addDays(self::TTL_DAYS),
        ])->save();

        return [$invitation, $plaintext];
    }

    /** Rotate the token and restart the clock, for a resend. */
    public function rotate(): string
    {
        $plaintext = Str::random(48);

        $this->forceFill([
            'token_hash' => hash('sha256', $plaintext),
            'expires_at' => now()->addDays(self::TTL_DAYS),
        ])->save();

        return $plaintext;
    }

    public static function findByPlaintext(string $plaintext): ?self
    {
        return static::where('token_hash', hash('sha256', $plaintext))->first();
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'role' => $this->role,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'expired' => $this->hasExpired(),
        ];
    }
}
