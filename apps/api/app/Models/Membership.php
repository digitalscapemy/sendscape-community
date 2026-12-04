<?php

namespace App\Models;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's seat on an account.
 *
 * account_user_id is the User row that IS the account (the tenant key);
 * member_user_id is the human. For a solo account the two are the same row,
 * with role owner - backfilled for every existing user, so this table is the
 * complete member list and the resolver never has to special-case "no rows".
 */
class Membership extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_user_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    public function isOwner(): bool
    {
        return $this->role === Roles::OWNER;
    }

    /**
     * The owner seat for a user's own account.
     *
     * Never null: an account created before this table existed, or by a
     * registration path that forgot to write one, falls back to an unsaved
     * owner row - which is exactly today's behaviour, not a lockout.
     */
    public static function ownerFor(User $user): self
    {
        $existing = static::query()
            ->where('account_user_id', $user->id)
            ->where('member_user_id', $user->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $membership = new self;
        $membership->forceFill([
            'account_user_id' => $user->id,
            'member_user_id' => $user->id,
            'role' => Roles::OWNER,
            'status' => self::STATUS_ACTIVE,
        ]);

        return $membership;
    }

    /** Create the owner seat for a brand-new account. */
    public static function createOwner(User $user): self
    {
        $membership = new self;
        $membership->forceFill([
            'account_user_id' => $user->id,
            'member_user_id' => $user->id,
            'role' => Roles::OWNER,
            'status' => self::STATUS_ACTIVE,
            'accepted_at' => now(),
        ])->save();

        return $membership;
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'status' => $this->status,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'user' => [
                'id' => $this->member?->id,
                'name' => $this->member?->name,
                'email' => $this->member?->email,
                'avatar' => $this->member?->avatar,
            ],
        ];
    }
}
