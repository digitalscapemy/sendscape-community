<?php

namespace App\Support;

use App\Models\User;
use App\Rules\PropertyMap;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Segment rules -> a contacts query.
 *
 *   {match: all|any, conditions: [{field, op, value?}, ...]}   (1..10)
 *
 * Fields: email | first_name | last_name | properties.<key> | group | subscribed.
 * Text ops: eq neq contains starts_with ends_with is_set is_empty (case-
 * insensitive via lower() on a grammar-wrapped column, so the same rules
 * compile on SQLite and Postgres; LIKE wildcards in values are escaped).
 * group: in_group | not_in_group (value = one of the account's group ids).
 * subscribed: is_subscribed | is_unsubscribed.
 *
 * NULL semantics (a judgement call, easy to flip here): neq and is_empty
 * treat a missing/NULL value as "not equal" / "empty"; is_set means present
 * and not blank. A group deleted after the segment referenced it simply
 * matches nothing (in_group) or everyone (not_in_group).
 *
 * validate() is the API boundary (throws ValidationException with a readable
 * message); apply() re-checks the shape and the property key before anything
 * is interpolated and throws InvalidArgumentException on a malformed rule -
 * BroadcastPreflight turns that into a refusal in words.
 */
final class SegmentQuery
{
    public const MAX_CONDITIONS = 10;

    public const TEXT_FIELDS = ['email', 'first_name', 'last_name'];

    public const TEXT_OPS = ['eq', 'neq', 'contains', 'starts_with', 'ends_with', 'is_set', 'is_empty'];

    public const GROUP_OPS = ['in_group', 'not_in_group'];

    public const SUBSCRIBED_OPS = ['is_subscribed', 'is_unsubscribed'];

    /** Ops that take a value. */
    public const VALUE_OPS = ['eq', 'neq', 'contains', 'starts_with', 'ends_with', 'in_group', 'not_in_group'];

    /**
     * @return array{match: string, conditions: list<array{field: string, op: string, value?: string|int}>}
     *
     * @throws ValidationException
     */
    public static function validate(mixed $rules, User $user): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['rules' => [$message]]);

        if (! is_array($rules)) {
            $fail('Segment rules must be an object with match and conditions.');
        }
        $match = $rules['match'] ?? 'all';
        if (! in_array($match, ['all', 'any'], true)) {
            $fail('match must be "all" or "any".');
        }
        $conditions = $rules['conditions'] ?? null;
        if (! is_array($conditions) || $conditions === []) {
            $fail('Add at least one condition.');
        }
        if (count($conditions) > self::MAX_CONDITIONS) {
            $fail('A segment may have at most '.self::MAX_CONDITIONS.' conditions.');
        }

        $clean = [];
        foreach (array_values($conditions) as $i => $condition) {
            $n = $i + 1;
            if (! is_array($condition) || ! is_string($condition['field'] ?? null) || ! is_string($condition['op'] ?? null)) {
                $fail("Condition {$n} is incomplete.");
            }
            $field = $condition['field'];
            $op = $condition['op'];
            $parsed = self::field($field);
            if ($parsed === null) {
                $fail("Condition {$n}: unknown field \"{$field}\".");
            }
            [$kind] = $parsed;
            $allowed = match ($kind) {
                'group' => self::GROUP_OPS,
                'subscribed' => self::SUBSCRIBED_OPS,
                default => self::TEXT_OPS,
            };
            if (! in_array($op, $allowed, true)) {
                $fail("Condition {$n}: \"{$op}\" cannot be used with {$field}.");
            }

            $out = ['field' => $field, 'op' => $op];
            if (in_array($op, self::VALUE_OPS, true)) {
                $value = $condition['value'] ?? null;
                if ($kind === 'group') {
                    $id = filter_var($value, FILTER_VALIDATE_INT);
                    if ($id === false || ! $user->contactGroups()->whereKey($id)->exists()) {
                        $fail("Condition {$n}: choose one of your groups.");
                    }
                    $out['value'] = (int) $id;
                } else {
                    if (! is_scalar($value) || trim((string) $value) === '') {
                        $fail("Condition {$n} needs a value.");
                    }
                    if (mb_strlen((string) $value) > 255) {
                        $fail("Condition {$n}: the value may be at most 255 characters.");
                    }
                    $out['value'] = trim((string) $value);
                }
            }
            $clean[] = $out;
        }

        return ['match' => $match, 'conditions' => $clean];
    }

    /**
     * @return array{0: string, 1: string|null}|null [kind, property key]
     */
    public static function field(string $field): ?array
    {
        if (in_array($field, self::TEXT_FIELDS, true)) {
            return ['text', null];
        }
        if ($field === 'group') {
            return ['group', null];
        }
        if ($field === 'subscribed') {
            return ['subscribed', null];
        }
        if (str_starts_with($field, 'properties.')) {
            $key = substr($field, strlen('properties.'));
            if (preg_match(PropertyMap::KEY_PATTERN, $key) && ! in_array($key, MergeTags::BUILT_INS, true)) {
                return ['property', $key];
            }
        }

        return null;
    }

    /**
     * @param  Builder  $contacts  an Eloquent query over the contacts table
     *
     * @throws InvalidArgumentException on a malformed rule set
     */
    public static function apply(Builder $contacts, array $rules): Builder
    {
        $match = $rules['match'] ?? 'all';
        $conditions = $rules['conditions'] ?? null;
        if (! in_array($match, ['all', 'any'], true) || ! is_array($conditions) || $conditions === []) {
            throw new InvalidArgumentException('Malformed segment rules.');
        }

        return $contacts->where(function (Builder $group) use ($conditions, $match) {
            foreach ($conditions as $condition) {
                $nested = fn (Builder $q) => self::applyCondition($q, $condition);
                $match === 'any' ? $group->orWhere($nested) : $group->where($nested);
            }
        });
    }

    private static function applyCondition(Builder $q, mixed $condition): void
    {
        if (! is_array($condition) || ! is_string($condition['field'] ?? null) || ! is_string($condition['op'] ?? null)) {
            throw new InvalidArgumentException('Malformed segment condition.');
        }
        $parsed = self::field($condition['field']) ?? throw new InvalidArgumentException("Unknown segment field \"{$condition['field']}\".");
        [$kind, $key] = $parsed;
        $op = $condition['op'];
        $value = $condition['value'] ?? null;

        if ($kind === 'subscribed') {
            match ($op) {
                'is_subscribed' => $q->whereNull('contacts.unsubscribed_at'),
                'is_unsubscribed' => $q->whereNotNull('contacts.unsubscribed_at'),
                default => throw new InvalidArgumentException("Bad subscribed op \"{$op}\"."),
            };

            return;
        }

        if ($kind === 'group') {
            $id = (int) $value;
            $inGroup = fn ($g) => $g->where('contact_groups.id', $id);
            match ($op) {
                'in_group' => $q->whereHas('groups', $inGroup),
                'not_in_group' => $q->whereDoesntHave('groups', $inGroup),
                default => throw new InvalidArgumentException("Bad group op \"{$op}\"."),
            };

            return;
        }

        // text | property. The key was charset-checked by field() above, so
        // the JSON path is safe; the grammar wraps it per driver.
        $column = $kind === 'property' ? "contacts.properties->{$key}" : "contacts.{$condition['field']}";
        $lower = 'lower('.$q->getQuery()->getGrammar()->wrap($column).')';
        $needle = mb_strtolower(trim((string) $value));
        $escaped = addcslashes($needle, '\\%_');
        $like = fn (string $pattern) => $q->whereRaw("{$lower} like ? escape '\\'", [$pattern]);

        match ($op) {
            'eq' => $q->whereRaw("{$lower} = ?", [$needle]),
            'neq' => $q->where(fn (Builder $w) => $w->whereNull($column)->orWhereRaw("{$lower} != ?", [$needle])),
            'contains' => $like("%{$escaped}%"),
            'starts_with' => $like("{$escaped}%"),
            'ends_with' => $like("%{$escaped}"),
            'is_set' => $q->whereNotNull($column)->where($column, '!=', ''),
            'is_empty' => $q->where(fn (Builder $w) => $w->whereNull($column)->orWhere($column, '')),
            default => throw new InvalidArgumentException("Bad text op \"{$op}\"."),
        };
    }
}
