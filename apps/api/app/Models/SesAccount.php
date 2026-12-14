<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One AWS account we send through (Superadmin > SES accounts).
 *
 * The default (main) account uses the env keys; others store their own,
 * encrypted. Keys are never returned by present() - only whether they are set
 * and the last four characters of the key id, so the operator can tell which
 * IAM key is in use.
 */
class SesAccount extends Model
{
    public const PURPOSES = ['main', 'probation'];

    protected $fillable = ['name', 'aws_account_id', 'purpose', 'access_key_id', 'secret_access_key', 'notes'];

    protected $hidden = ['access_key_id', 'secret_access_key'];

    protected function casts(): array
    {
        return [
            'access_key_id' => 'encrypted',
            'secret_access_key' => 'encrypted',
            'uses_env_credentials' => 'boolean',
            'is_default' => 'boolean',
            'last_check' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }

    /** @return array{key: string, secret: string}|null Null = use the env keys. */
    public function credentials(): ?array
    {
        if ($this->uses_env_credentials || ! $this->access_key_id || ! $this->secret_access_key) {
            return null;
        }

        return ['key' => $this->access_key_id, 'secret' => $this->secret_access_key];
    }

    public function hasOwnKeys(): bool
    {
        return ! $this->uses_env_credentials && $this->access_key_id && $this->secret_access_key;
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'aws_account_id' => $this->aws_account_id,
            'purpose' => $this->purpose,
            'is_default' => $this->is_default,
            'uses_env_credentials' => $this->uses_env_credentials,
            'has_keys' => $this->uses_env_credentials || (bool) $this->hasOwnKeys(),
            'access_key_hint' => $this->access_key_id ? '…'.substr($this->access_key_id, -4) : null,
            'notes' => $this->notes,
            'last_check' => $this->last_check,
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
        ];
    }
}
