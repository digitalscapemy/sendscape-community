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
        // Sender personas (persona()): the founder signs welcome and news,
        // support signs account and appeal mail. Security, billing and
        // codes stay from the brand.
        'founder_name' => 60,
        'founder_email' => 255,
        'support_name' => 60,
    ];

    /**
     * Which persona sends which platform email (keyed by template/event key).
     * Anything not listed goes out from the brand (MAIL_FROM_ADDRESS).
     */
    public const PERSONA_EVENTS = [
        'founder' => ['account.welcome', 'news.announcement', 'news.announcement_test'],
        'support' => [
            'account.paused', 'account.review', 'account.operator_message', 'account.suspended', 'account.resumed',
            'appeal.received', 'appeal.needs_info', 'appeal.decided',
            'reputation.warning', 'domain.region_moved',
        ],
    ];

    public const DEFAULT_ACCENT = '#6d28d9';

    public const CACHE_KEY = 'mail:branding:v2';

    /** @return array{logo_url: string, accent_color: string, footer_text: string, support_email: string} */
    public function resolved(): array
    {
        $stored = $this->stored();

        return [
            'logo_url' => $stored['logo_url'] ?: $this->defaultLogoUrl(),
            'accent_color' => $stored['accent_color'] ?: self::DEFAULT_ACCENT,
            'footer_text' => $stored['footer_text'] ?: 'Sendscape - email infrastructure for developers.',
            'support_email' => $stored['support_email'] ?: (string) (config('mail.sales_inbox') ?: Brand::supportEmail()),
            'founder_name' => $stored['founder_name'] ?: 'Mikhail',
            'founder_email' => $stored['founder_email'] ?: $this->defaultFounderEmail(),
            'support_name' => $stored['support_name'] ?: 'Wan',
        ];
    }

    /**
     * The From for a platform email: a person for $templateKey's persona
     * ("Mikhail from Sendscape" / "Wan from Sendscape"), null = the brand
     * default. Replies always go to the support address.
     *
     * @return array{name: string, email: string, reply_to: string}|null
     */
    public function persona(string $templateKey): ?array
    {
        foreach (self::PERSONA_EVENTS as $persona => $events) {
            if (! in_array($templateKey, $events, true)) {
                continue;
            }

            $b = $this->resolved();
            $brand = (string) (config('app.name') ?: 'Sendscape');

            return [
                'name' => ($persona === 'founder' ? $b['founder_name'] : $b['support_name']).' from '.$brand,
                'email' => $persona === 'founder' ? $b['founder_email'] : $b['support_email'],
                'reply_to' => $b['support_email'],
            ];
        }

        return null;
    }

    protected function defaultFounderEmail(): string
    {
        $host = parse_url((string) config('app.frontend_url'), PHP_URL_HOST) ?: 'localhost';

        return 'mikhail@'.preg_replace('/^www\./', '', $host);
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
            'founder_name' => 'Mikhail',
            'founder_email' => $this->defaultFounderEmail(),
            'support_name' => 'Wan',
        ];
    }
}
