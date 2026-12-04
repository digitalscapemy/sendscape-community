<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\Brand;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The brand chrome around every platform email - logo, accent colour,
 * footer line, support address. Stored in `settings` under mail.* and edited
 * in superadmin > Email templates > Branding; a blank field falls back to the
 * default below, so clearing one is always a safe way back.
 */
class MailBranding
{
    /** Editable fields => max length. */
    public const FIELDS = [
        'logo_url' => 1000,
        'accent_color' => 7,
        'footer_text' => 300,
        'support_email' => 255,
    ];

    public const DEFAULT_ACCENT = '#6d28d9';

    public const CACHE_KEY = 'mail:branding:v1';

    /** @return array{logo_url: string, accent_color: string, footer_text: string, support_email: string} */
    public function resolved(): array
    {
        $stored = $this->stored();

        return [
            'logo_url' => $stored['logo_url'] ?: $this->defaultLogoUrl(),
            'accent_color' => $stored['accent_color'] ?: self::DEFAULT_ACCENT,
            'footer_text' => $stored['footer_text'] ?: 'Sendscape - email infrastructure for developers.',
            'support_email' => $stored['support_email'] ?: (string) (config('mail.sales_inbox') ?: Brand::supportEmail()),
        ];
    }

    /** What the operator actually saved (nulls = default). */
    public function stored(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, function () {
                $out = [];
                foreach (array_keys(self::FIELDS) as $field) {
                    $out[$field] = Setting::get("mail.$field");
                }

                return $out;
            });
        } catch (Throwable) {
            return array_fill_keys(array_keys(self::FIELDS), null);
        }
    }

    public function set(string $field, ?string $value): void
    {
        $value = $value === null ? null : trim($value);
        Setting::set("mail.$field", $value === '' ? null : $value);
        Cache::forget(self::CACHE_KEY);
    }

    public function defaultLogoUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/email/sendscape-logo.png';
    }

    /** Defaults, for the admin form's placeholders. */
    public function defaults(): array
    {
        return [
            'logo_url' => $this->defaultLogoUrl(),
            'accent_color' => self::DEFAULT_ACCENT,
            'footer_text' => 'Sendscape - email infrastructure for developers.',
            'support_email' => (string) (config('mail.sales_inbox') ?: Brand::supportEmail()),
        ];
    }
}
