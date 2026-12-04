<?php

namespace App\Models;

use App\Support\AccountTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Suppression extends Model
{
    protected $fillable = [
        'user_id', 'address', 'reason', 'detail',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The `data` object of suppression.* webhook events.
     *
     * @return array<string, mixed>
     */
    public function presentPublic(): array
    {
        return [
            'id' => $this->id,
            'address' => $this->address,
            'reason' => $this->reason,
            'detail' => $this->detail,
            'created_at' => AccountTime::iso($this->created_at, $this->user_id),
        ];
    }

    /**
     * Is this address suppressed for this customer? Their OWN list only.
     *
     * Rows with user_id null are PLATFORM suppressions: a bounce or complaint
     * SES reported that matches no customer send - in practice Sendscape's own
     * mail (receipts, alerts, newsletters) or an event for a log already
     * pruned. They used to apply to every customer, so one complaint about a
     * Sendscape announcement blocked that person's receipts from every shop
     * on the platform, with nobody able to see or lift it. They now gate only
     * PlatformMailer (isPlatformSuppressed) and are managed in superadmin.
     */
    public static function isSuppressedFor(User $user, string $address): bool
    {
        $address = strtolower(trim($address));

        return static::whereRaw('LOWER(address) = ?', [$address])
            ->where('user_id', $user->id)
            ->exists();
    }

    /** Is this address on the platform list (our own mail bounced or was reported)? */
    public static function isPlatformSuppressed(string $address): bool
    {
        return static::whereRaw('LOWER(address) = ?', [strtolower(trim($address))])
            ->whereNull('user_id')
            ->exists();
    }
}
