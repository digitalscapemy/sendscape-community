<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Thin wrapper over config/notifications.php, in the shape of App\Support\Plans.
 *
 * Every lookup goes through get(), which throws on an unknown key. That is
 * deliberate: a mistyped event should fail a test loudly rather than quietly
 * never mail anybody.
 */
class NotificationCatalog
{
    /** Categories a user may actually toggle. `security` is absent on purpose. */
    public const TOGGLEABLE = ['operational', 'product_news', 'usage_digest', 'policy_updates'];

    /** The preference column backing each toggleable category. */
    protected const COLUMNS = [
        'operational' => 'notify_operational',
        'product_news' => 'notify_product_news',
        'usage_digest' => 'notify_usage_digest',
        'policy_updates' => 'notify_policy_updates',
    ];

    /**
     * @return array{category: string, always: bool}
     *
     * Indexed straight off the array rather than through config() or Arr::get:
     * event keys contain dots ("billing.receipt"), and both of those helpers
     * read a dot as nesting, so they resolve every key here to null. Getting
     * this wrong silently disables ALL platform mail, because each caller
     * wraps its send in a try/catch that would swallow the exception.
     */
    public static function get(string $eventKey): array
    {
        $event = config('notifications.events', [])[$eventKey] ?? null;

        if (! is_array($event)) {
            throw new InvalidArgumentException("Unknown notification event [{$eventKey}].");
        }

        return $event;
    }

    public static function categoryOf(string $eventKey): string
    {
        return static::get($eventKey)['category'];
    }

    public static function isAlways(string $eventKey): bool
    {
        return (bool) static::get($eventKey)['always'];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(config('notifications.events', []));
    }

    /** @return list<string> */
    public static function toggleableCategories(): array
    {
        return static::TOGGLEABLE;
    }

    public static function columnFor(string $category): string
    {
        if (! isset(static::COLUMNS[$category])) {
            throw new InvalidArgumentException("Category [{$category}] is not toggleable.");
        }

        return static::COLUMNS[$category];
    }
}
