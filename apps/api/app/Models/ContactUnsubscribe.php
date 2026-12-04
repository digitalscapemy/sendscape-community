<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * An opt-out that outlived its contact row. Written when an unsubscribed
 * contact is deleted; applied when the same address is added or imported
 * again; cleared only by an explicit resubscribe in the dashboard.
 */
class ContactUnsubscribe extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['unsubscribed_at' => 'datetime'];
    }

    /** Keep the opt-out of a contact about to be deleted. No-op if subscribed. */
    public static function rememberFor(Contact $contact): void
    {
        if ($contact->unsubscribed_at === null) {
            return;
        }

        static::query()->insertOrIgnore([
            'user_id' => $contact->user_id,
            'email' => $contact->email,
            'unsubscribed_at' => $contact->unsubscribed_at,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Remembered opt-outs among these addresses, email => when.
     *
     * @param  list<string>  $emails  normalized (lowercase) addresses
     * @return array<string, CarbonInterface>
     */
    public static function forEmails(int $userId, array $emails): array
    {
        if ($emails === []) {
            return [];
        }

        return static::where('user_id', $userId)
            ->whereIn('email', $emails)
            ->get(['email', 'unsubscribed_at'])
            ->mapWithKeys(fn (self $row) => [$row->email => $row->unsubscribed_at])
            ->all();
    }
}
