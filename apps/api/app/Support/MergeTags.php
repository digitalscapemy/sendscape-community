<?php

namespace App\Support;

use App\Models\Contact;

/**
 * {{tag}} / {{tag|fallback}} substitution for broadcasts.
 *
 * Data is escaped, templates are not: a contact-derived value is HTML-escaped
 * in the HTML body and used raw in the subject; fallback text is the author's
 * own template and is left exactly as written (TipTap has already
 * entity-encoded it - escaping again would double-encode "&amp;"). An unknown
 * tag with no fallback renders as nothing rather than as raw braces, so a
 * typo can never leak "{{frist_name}}" to a reader. Built-ins win over a
 * same-named custom property.
 */
class MergeTags
{
    public const PATTERN = '/\{\{\s*([a-z0-9_]{1,40})\s*(?:\|([^}]*))?\}\}/';

    public const BUILT_INS = ['first_name', 'last_name', 'email', 'unsubscribe_url'];

    /**
     * Values for one recipient: custom properties first, built-ins on top.
     * Every value is cleaned - a CSV cell with a newline must never reach a
     * Subject header.
     *
     * @return array<string, string>
     */
    public static function valuesFor(?Contact $contact, string $unsubscribeUrl): array
    {
        $values = [];

        $properties = $contact?->properties;
        if (is_array($properties)) {
            foreach ($properties as $key => $value) {
                if (is_string($key) && preg_match('/^[a-z0-9_]{1,40}$/', $key) && is_scalar($value)) {
                    $values[$key] = self::clean((string) $value);
                }
            }
        }

        $values['first_name'] = self::clean((string) ($contact?->first_name ?? ''));
        $values['last_name'] = self::clean((string) ($contact?->last_name ?? ''));
        $values['email'] = self::clean((string) ($contact?->email ?? ''));
        $values['unsubscribe_url'] = $unsubscribeUrl;

        return $values;
    }

    /**
     * @param  array<string, string|null>  $values
     */
    public static function render(string $template, array $values, bool $escapeHtml): string
    {
        return (string) preg_replace_callback(self::PATTERN, function (array $m) use ($values, $escapeHtml) {
            $value = $values[$m[1]] ?? '';
            if ($value !== null && $value !== '') {
                return $escapeHtml ? e((string) $value) : (string) $value;
            }

            return isset($m[2]) ? trim($m[2]) : '';
        }, $template);
    }

    /**
     * Distinct tag names used by a template (any form: bare, spaced, with a
     * fallback). Drives the "unknown tag" warning in the preview.
     *
     * @return list<string>
     */
    public static function tags(string $template): array
    {
        preg_match_all(self::PATTERN, $template, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    /** Trim + strip control characters (CR/LF included). */
    public static function clean(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }
}
