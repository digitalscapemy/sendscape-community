<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An operator's API token for the superadmin routes (local admin MCP / CLI).
 * Plaintext is shown once at mint time; only its SHA-256 is kept.
 * AuthenticateSuperadminToken is the only place it is accepted.
 */
class SuperadminToken extends Model
{
    public const PREFIX = 'sa_';

    public const SCOPE_READ = 'read';

    /** Days an operator may choose; no open-ended tokens. */
    public const LIFETIMES = [7, 30, 90];

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'allowed_ips' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  list<string>  $ips
     * @return array{0: self, 1: string} [row, plaintext]
     */
    public static function mint(User $user, string $name, int $days, array $ips = []): array
    {
        $plain = self::PREFIX.Str::random(48);

        $token = new self;
        $token->forceFill([
            'user_id' => $user->id,
            'name' => $name,
            'token_hash' => hash('sha256', $plain),
            'prefix' => substr($plain, 0, 10),
            'scopes' => [self::SCOPE_READ],
            'allowed_ips' => $ips ?: null,
            'expires_at' => now()->addDays($days),
        ])->save();

        return [$token, $plain];
    }

    public static function findByPlain(string $plain): ?self
    {
        return self::where('token_hash', hash('sha256', $plain))->first();
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function allowsIp(?string $ip): bool
    {
        $list = $this->allowed_ips ?? [];

        return $list === [] || ($ip !== null && \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, $list));
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'prefix' => $this->prefix,
            'scopes' => $this->scopes,
            'allowed_ips' => $this->allowed_ips ?? [],
            'expires_at' => $this->expires_at?->toIso8601String(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'last_used_ip' => $this->last_used_ip,
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'owner' => $this->user?->email,
        ];
    }
}
