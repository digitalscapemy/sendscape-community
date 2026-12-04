<?php

namespace App\Models;

use App\Rules\PropertyMap;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class Contact extends Model
{
    protected $fillable = [
        'user_id', 'email', 'first_name', 'last_name', 'properties', 'unsubscribed_at',
    ];

    protected function casts(): array
    {
        return [
            'unsubscribed_at' => 'datetime',
            'properties' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Contact $contact) {
            $contact->email = static::normalizeEmail($contact->email);
            $contact->unsubscribe_token ??= Str::random(40);
        });
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Bulk inserts (import) bypass model events, so rows must carry the token
     * and normalized email themselves. Keep in sync with the creating hook.
     */
    public static function rowForInsert(int $userId, array $row, CarbonInterface $now): array
    {
        return [
            'user_id' => $userId,
            'email' => static::normalizeEmail($row['email']),
            'first_name' => $row['first_name'] ?? null,
            'last_name' => $row['last_name'] ?? null,
            // insertOrIgnore bypasses casts too - encode by hand.
            'properties' => ($props = PropertyMap::sanitize($row['properties'] ?? null)) ? json_encode($props) : null,
            'unsubscribe_token' => Str::random(40),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Every property key this account uses, for the insert-tag menu and the
     * segment builder. Computed in PHP over the newest 1,000 rows that have
     * any - no jsonb_object_keys / json_each divergence between drivers.
     *
     * @return list<string>
     */
    public static function propertyKeysFor(User $user): array
    {
        $keys = [];
        $user->contacts()->whereNotNull('properties')->latest('id')->limit(1000)->pluck('properties')
            ->each(function ($properties) use (&$keys) {
                foreach ((array) $properties as $key => $value) {
                    $keys[$key] = true;
                }
            });
        ksort($keys);

        return array_keys($keys);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(ContactGroup::class, 'contact_group_members');
    }

    public function scopeSubscribed(Builder $query): Builder
    {
        return $query->whereNull('unsubscribed_at');
    }

    public function isSubscribed(): bool
    {
        return $this->unsubscribed_at === null;
    }

    /**
     * Idempotent: the first unsubscribe instant wins, so replayed one-click
     * POSTs and duplicate complaint webhooks never move the timestamp.
     */
    public function markUnsubscribed(): void
    {
        if ($this->unsubscribed_at === null) {
            $this->forceFill(['unsubscribed_at' => now()])->save();
        }
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            // (object) so an empty map serialises as {} rather than [].
            'properties' => (object) ($this->properties ?? []),
            'subscribed' => $this->isSubscribed(),
            'unsubscribed_at' => $this->unsubscribed_at,
            'groups' => $this->groups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values(),
            'created_at' => $this->created_at,
        ];
    }
}
