<?php

namespace App\Rules;

use App\Support\MergeTags;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The custom-properties map on a contact: up to 20 keys of [a-z0-9_]{1,40},
 * text values up to 255 characters. Built-in merge fields are refused as
 * keys - built-ins always win at render time, so a "first_name" property
 * could never be reached and would only confuse.
 *
 * The key charset is load-bearing: SegmentQuery interpolates a validated key
 * into a JSON path. sanitize() is the lenient twin for CSV imports (drop what
 * does not fit, keep the row); the rule is the strict one for the forms.
 */
class PropertyMap implements ValidationRule
{
    public const MAX_KEYS = 20;

    public const MAX_VALUE_LENGTH = 255;

    public const KEY_PATTERN = '/^[a-z0-9_]{1,40}$/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            $fail('Properties must be an object of key/value pairs.');

            return;
        }
        if (count($value) > self::MAX_KEYS) {
            $fail('A contact may have at most '.self::MAX_KEYS.' properties.');

            return;
        }
        foreach ($value as $key => $v) {
            if (! is_string($key) || ! preg_match(self::KEY_PATTERN, $key)) {
                $fail("Property names must be 1-40 lowercase letters, digits or underscores (\"{$key}\" is not).");

                return;
            }
            if (in_array($key, MergeTags::BUILT_INS, true)) {
                $fail("\"{$key}\" is a built-in field - set it on the contact itself.");

                return;
            }
            if ($v !== null && ! is_scalar($v)) {
                $fail("Property \"{$key}\" must be text.");

                return;
            }
            if ($v !== null && mb_strlen((string) $v) > self::MAX_VALUE_LENGTH) {
                $fail("Property \"{$key}\" may be at most ".self::MAX_VALUE_LENGTH.' characters.');

                return;
            }
        }
    }

    /**
     * Storage shape from any input: keys that fit, string values trimmed and
     * capped, empties dropped, first MAX_KEYS kept. Null when nothing remains
     * so the column reads NULL rather than {}.
     *
     * @return array<string, string>|null
     */
    public static function sanitize(mixed $input): ?array
    {
        if (! is_array($input)) {
            return null;
        }
        $out = [];
        foreach ($input as $key => $value) {
            if (! is_string($key) || ! preg_match(self::KEY_PATTERN, $key) || in_array($key, MergeTags::BUILT_INS, true) || ! is_scalar($value)) {
                continue;
            }
            $text = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $value) ?? '');
            if ($text === '') {
                continue;
            }
            $out[$key] = mb_substr($text, 0, self::MAX_VALUE_LENGTH);
            if (count($out) === self::MAX_KEYS) {
                break;
            }
        }

        return $out === [] ? null : $out;
    }
}
