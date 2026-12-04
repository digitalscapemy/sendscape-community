<?php

namespace App\Support;

/**
 * In-memory rule evaluation for automation `condition` steps and
 * `wait_for_event` filters. Same shape as Resend's:
 *
 *   {type: rule, field: "event.plan", operator: "eq", value: "pro"}
 *   {type: and|or, rules: [...]}
 *
 * `value` may be a literal or {var: "event.order_id"}. A field or variable
 * that does not exist never matches (except `exists`/`is_empty`, which are
 * about exactly that). Comparisons of strings are case-sensitive, as in
 * Resend - a condition is code, not a search box.
 */
final class AutomationRules
{
    public const OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'contains', 'starts_with', 'ends_with', 'exists', 'is_empty'];

    public const NO_VALUE = ['exists', 'is_empty'];

    public const MAX_DEPTH = 3;

    public const MAX_RULES = 20;

    private const MISSING = "\0missing";

    /**
     * @param  array  $fieldCtx  where `field` is read from: {event, contact, wait_events}
     * @param  array|null  $valueCtx  where `{var}` values are read from (defaults to $fieldCtx)
     */
    public static function evaluate(array $rule, array $fieldCtx, ?array $valueCtx = null): bool
    {
        $valueCtx ??= $fieldCtx;
        $type = $rule['type'] ?? 'rule';

        if ($type === 'and' || $type === 'or') {
            $rules = (array) ($rule['rules'] ?? []);
            if ($rules === []) {
                return false;
            }
            foreach ($rules as $child) {
                $hit = is_array($child) && self::evaluate($child, $fieldCtx, $valueCtx);
                if ($type === 'or' && $hit) {
                    return true;
                }
                if ($type === 'and' && ! $hit) {
                    return false;
                }
            }

            return $type === 'and';
        }

        $actual = self::resolve((string) ($rule['field'] ?? ''), $fieldCtx);
        $op = $rule['operator'] ?? 'eq';

        if ($op === 'exists') {
            return $actual !== self::MISSING && $actual !== null;
        }
        if ($op === 'is_empty') {
            return $actual === self::MISSING || $actual === null || $actual === '' || $actual === [];
        }
        if ($actual === self::MISSING) {
            return false;
        }

        $expected = $rule['value'] ?? null;
        if (is_array($expected) && isset($expected['var'])) {
            $expected = self::resolve((string) $expected['var'], $valueCtx);
            if ($expected === self::MISSING) {
                return false;
            }
        }

        return match ($op) {
            'eq' => self::equals($actual, $expected),
            'neq' => ! self::equals($actual, $expected),
            'gt', 'gte', 'lt', 'lte' => self::compare($actual, $expected, $op),
            'contains' => is_array($actual)
                ? in_array($expected, $actual, false)
                : (is_scalar($actual) && is_scalar($expected) && str_contains((string) $actual, (string) $expected)),
            'starts_with' => is_scalar($actual) && is_scalar($expected) && str_starts_with((string) $actual, (string) $expected),
            'ends_with' => is_scalar($actual) && is_scalar($expected) && str_ends_with((string) $actual, (string) $expected),
            default => false,
        };
    }

    /**
     * Read a dotted path. `wait_events.<name>.<field>` matches the LONGEST
     * event name present, because event names contain dots themselves
     * (wait_events.order.shipped.order_id). `contact.<key>` falls back to the
     * contact's custom properties, so contact.plan and
     * contact.properties.plan both work.
     */
    public static function resolve(string $path, array $ctx): mixed
    {
        $parts = explode('.', $path, 2);
        $ns = $parts[0];
        $rest = $parts[1] ?? '';

        if ($rest === '' || ! array_key_exists($ns, $ctx)) {
            return self::MISSING;
        }

        if ($ns === 'wait_events') {
            $events = (array) $ctx['wait_events'];
            $names = array_keys($events);
            usort($names, fn ($a, $b) => strlen((string) $b) - strlen((string) $a));
            foreach ($names as $name) {
                if (str_starts_with($rest, $name.'.')) {
                    return self::dig((array) $events[$name], substr($rest, strlen($name) + 1));
                }
            }

            return self::MISSING;
        }

        $value = self::dig((array) $ctx[$ns], $rest);
        if ($value === self::MISSING && $ns === 'contact' && ! str_contains($rest, '.')) {
            $value = self::dig((array) ($ctx['contact']['properties'] ?? []), $rest);
        }

        return $value;
    }

    /** Is the result of resolve() a real value? */
    public static function found(mixed $value): bool
    {
        return $value !== self::MISSING;
    }

    private static function dig(array $data, string $path): mixed
    {
        $current = $data;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return self::MISSING;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    private static function equals(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        if (is_bool($a) || is_bool($b)) {
            return self::bool($a) === self::bool($b);
        }

        return $a === $b || (is_scalar($a) && is_scalar($b) && (string) $a === (string) $b);
    }

    private static function bool(mixed $v): ?bool
    {
        return is_bool($v) ? $v : filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    private static function compare(mixed $a, mixed $b, string $op): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            $a = (float) $a;
            $b = (float) $b;
        } elseif (is_string($a) && is_string($b) && ($ta = strtotime($a)) !== false && ($tb = strtotime($b)) !== false) {
            // Dates compare as dates ("2026-10-01" < "2026-11-01").
            $a = $ta;
            $b = $tb;
        } else {
            return false;
        }

        return match ($op) {
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'lt' => $a < $b,
            'lte' => $a <= $b,
        };
    }

    /**
     * Shape check. Returns the first problem in words, or null.
     *
     * @param  list<string>  $fieldNamespaces  allowed for `field`
     * @param  list<string>  $varNamespaces  allowed for `{var}` values
     */
    public static function problem(mixed $rule, array $fieldNamespaces, array $varNamespaces, int $depth = 0, int &$count = 0): ?string
    {
        if (! is_array($rule)) {
            return 'Each rule must be an object.';
        }
        if (++$count > self::MAX_RULES) {
            return 'A condition can have at most '.self::MAX_RULES.' rules.';
        }

        $type = $rule['type'] ?? null;

        if ($type === 'and' || $type === 'or') {
            if ($depth >= self::MAX_DEPTH) {
                return 'Rule groups can be nested at most '.self::MAX_DEPTH.' deep.';
            }
            $rules = $rule['rules'] ?? null;
            if (! is_array($rules) || $rules === [] || ! array_is_list($rules)) {
                return 'An "'.$type.'" group needs at least one rule.';
            }
            foreach ($rules as $child) {
                if ($p = self::problem($child, $fieldNamespaces, $varNamespaces, $depth + 1, $count)) {
                    return $p;
                }
            }

            return null;
        }

        if ($type !== 'rule') {
            return 'Rule type must be "rule", "and" or "or".';
        }

        $field = $rule['field'] ?? null;
        if (! is_string($field) || ! self::pathOk($field, $fieldNamespaces)) {
            return 'Pick a field starting with '.self::list($fieldNamespaces).'.';
        }

        $op = $rule['operator'] ?? null;
        if (! in_array($op, self::OPERATORS, true)) {
            return 'Unknown operator.';
        }
        if (in_array($op, self::NO_VALUE, true)) {
            return null;
        }

        if (! array_key_exists('value', $rule)) {
            return 'This operator needs a value.';
        }
        $value = $rule['value'];
        if (is_array($value)) {
            if (! isset($value['var']) || ! is_string($value['var']) || ! self::pathOk($value['var'], $varNamespaces)) {
                return 'A variable value must start with '.self::list($varNamespaces).'.';
            }
        } elseif (is_string($value) && mb_strlen($value) > 500) {
            return 'Values are limited to 500 characters.';
        }

        return null;
    }

    private static function pathOk(string $path, array $namespaces): bool
    {
        if (! preg_match('/^[A-Za-z0-9_.:\-]{3,200}$/', $path)) {
            return false;
        }
        foreach ($namespaces as $ns) {
            if (str_starts_with($path, $ns.'.') && strlen($path) > strlen($ns) + 1) {
                return true;
            }
        }

        return false;
    }

    private static function list(array $namespaces): string
    {
        return implode(', ', array_map(fn ($n) => '"'.$n.'."', $namespaces));
    }
}
