<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WebhookEndpoint extends Model
{
    /** Everything a customer can subscribe to today. */
    public const EVENTS = [
        'email.sent', 'email.delivered', 'email.delivery_delayed', 'email.bounced', 'email.complained', 'email.failed',
        'email.opened', 'email.clicked',
        'email.received',
        'suppression.created', 'suppression.deleted',
    ];

    /** Consecutive final failures before the endpoint is switched off. */
    public const DISABLE_AFTER_FAILURES = 50;

    protected $fillable = ['url', 'events', 'description', 'enabled'];

    protected $hidden = ['secret'];

    protected $attributes = [
        'enabled' => true,
        'failure_streak' => 0,
    ];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'enabled' => 'boolean',
            'secret' => 'encrypted',
            'failure_streak' => 'integer',
            'disabled_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'endpoint_id');
    }

    /**
     * Create an endpoint. Returns [endpoint, secret] - the secret is shown
     * once; it is stored encrypted (readable, we sign with it), so "rotate"
     * is the only way to see a new one.
     *
     * @param  list<string>  $events
     * @return array{0: self, 1: string}
     */
    public static function mint(User $user, string $url, array $events, ?string $description = null): array
    {
        $secret = self::newSecret();

        $endpoint = new self([
            'url' => $url,
            'events' => array_values(array_unique($events)),
            'description' => $description,
        ]);
        $endpoint->user_id = $user->id;
        $endpoint->secret = $secret;
        $endpoint->save();

        return [$endpoint, $secret];
    }

    public function rotateSecret(): string
    {
        $secret = self::newSecret();
        $this->secret = $secret;
        $this->save();

        return $secret;
    }

    protected static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    public function subscribedTo(string $event): bool
    {
        return in_array($event, $this->events ?? [], true);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'description' => $this->description,
            'events' => array_values($this->events ?? []),
            'enabled' => (bool) $this->enabled,
            'failure_streak' => (int) $this->failure_streak,
            'disabled_at' => $this->disabled_at?->toIso8601String(),
            'last_success_at' => $this->last_success_at?->toIso8601String(),
            'last_failure_at' => $this->last_failure_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
