<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SmtpCredential extends Model
{
    protected $fillable = [
        'user_id', 'label', 'username', 'password_hash', 'active', 'last_used_at',
    ];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Mint SMTP credentials. Returns [model, plaintext password] - shown once.
     *
     * @return array{0: self, 1: string}
     */
    public static function mint(User $user, ?string $label = null): array
    {
        $username = 'ss_'.Str::lower(Str::random(16));
        $password = Str::random(24);

        $cred = $user->smtpCredentials()->create([
            'label' => $label,
            'username' => $username,
            'password_hash' => Hash::make($password),
        ]);

        return [$cred, $password];
    }

    public function checkPassword(string $password): bool
    {
        return Hash::check($password, $this->password_hash);
    }
}
