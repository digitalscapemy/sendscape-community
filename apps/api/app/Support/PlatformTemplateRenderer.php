<?php

namespace App\Support;

use App\Services\MailBranding;

/**
 * Turns a platform template (default or operator override) plus a Mailable's
 * values into a finished subject + HTML document.
 *
 * Order matters:
 *   1. {{#if}} blocks      - on the raw template, before any value lands in it
 *   2. {{var}} merge tags  - values escaped here (raw vars excepted); "[" is
 *                            entity-encoded too, so a customer named
 *                            "[button ...]" cannot inject a shortcode
 *   3. [shortcodes]        - expanded into email-safe tables
 *   4. bare h1/h2/h3/p/a/ul/li get the house inline style (mail clients drop
 *      <style> often enough that inline is the only reliable styling)
 *   5. wrapped in mail.platform (header with the logo, footer)
 */
class PlatformTemplateRenderer
{
    public const IF_PATTERN = '/\{\{#if\s+([a-z0-9_]{1,40})\s*\}\}((?:(?!\{\{#if\s).)*?)(?:\{\{else\}\}((?:(?!\{\{#if\s).)*?))?\{\{\/if\}\}/s';

    public function __construct(protected MailBranding $branding) {}

    /**
     * @param  array<string, scalar|null>  $vars
     * @param  array{subject?: ?string, preheader?: ?string, html?: ?string}  $draft  unsaved edits (preview)
     * @return array{subject: string, preheader: string, body: string, html: string}
     */
    public function render(string $key, array $vars, array $draft = [], ?string $unsubscribeUrl = null): array
    {
        $def = PlatformTemplates::get($key);
        $override = PlatformTemplateStore::find($key) ?? [];

        $subject = $this->pick($draft, $override, 'subject') ?? $def['subject'];
        $preheader = $this->pick($draft, $override, 'preheader') ?? $def['preheader'];
        $html = $this->pick($draft, $override, 'html') ?? PlatformTemplates::defaultHtml($key);

        $brand = $this->branding->resolved();
        $values = $this->globals($brand) + array_map(fn ($v) => $v === null ? '' : (string) $v, $vars);

        $body = $this->renderBody($html, $values, PlatformTemplates::rawVars($key), $brand['accent_color']);

        return [
            'subject' => $this->renderText($subject, $values),
            'preheader' => $this->renderText((string) $preheader, $values),
            'body' => $body,
            'html' => view('mail.platform', [
                'body' => $body,
                'preheader' => $this->renderText((string) $preheader, $values),
                'brand' => $brand,
                'unsubscribeUrl' => $unsubscribeUrl,
            ])->render(),
        ];
    }

    /** Tags the template uses that this key does not provide. */
    public function unknownTags(string $key, string $template): array
    {
        $known = [...array_keys(PlatformTemplates::GLOBAL_VARS + PlatformTemplates::get($key)['vars']), 'else'];
        preg_match_all('/\{\{#if\s+([a-z0-9_]{1,40})\s*\}\}/', $template, $ifs);

        return array_values(array_diff(
            array_unique(array_merge(MergeTags::tags($template), $ifs[1] ?? [])),
            $known,
        ));
    }

    /** Subject / preheader: conditionals + merge tags, no HTML, one line. */
    public function renderText(string $template, array $values): string
    {
        $text = $this->conditionals($template, $values);
        $clean = array_map(fn ($v) => MergeTags::clean((string) $v), $values);

        return MergeTags::clean(MergeTags::render($text, $clean, false));
    }

    public function renderBody(string $template, array $values, array $rawVars, string $accent): string
    {
        $html = $this->conditionals($template, $values);

        $escaped = [];
        foreach ($values as $name => $value) {
            $escaped[$name] = in_array($name, $rawVars, true)
                ? $value
                : str_replace(['[', ']'], ['&#91;', '&#93;'], e($value));
        }
        $html = MergeTags::render($html, $escaped, false);

        return $this->styleBareTags($this->shortcodes($html, $accent), $accent);
    }

    protected function pick(array $draft, array $override, string $field): ?string
    {
        if (array_key_exists($field, $draft)) {
            return $draft[$field] === null || $draft[$field] === '' ? null : $draft[$field];
        }

        $value = $override[$field] ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    protected function globals(array $brand): array
    {
        return [
            'app_name' => 'Sendscape',
            'dashboard_url' => DashboardUrl::to(),
            'support_email' => $brand['support_email'],
            'year' => (string) now()->year,
        ];
    }

    /** Innermost-first, so {{#if}} may nest. Truthy = not empty and not "0". */
    protected function conditionals(string $template, array $values): string
    {
        for ($i = 0; $i < 50; $i++) {
            $next = preg_replace_callback(self::IF_PATTERN, function (array $m) use ($values) {
                $value = trim((string) ($values[$m[1]] ?? ''));

                return $value !== '' && $value !== '0' ? $m[2] : ($m[3] ?? '');
            }, $template);

            if ($next === null || $next === $template) {
                break;
            }
            $template = $next;
        }

        return $template;
    }

    protected function shortcodes(string $html, string $accent): string
    {
        $tint = self::mix($accent, '#ffffff', 0.92);
        $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $mono = "'SFMono-Regular',Menlo,Consolas,'Liberation Mono',monospace";

        $html = preg_replace_callback('/\[button\s+url="([^"]*)"\](.*?)\[\/button\]/s', fn ($m) => <<<HTML
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:28px 0 8px;"><tr><td align="center" bgcolor="{$accent}" style="border-radius:10px;background:{$accent};"><a href="{$m[1]}" target="_blank" class="ss-btn" style="display:inline-block;padding:14px 28px;font-family:{$font};font-size:15px;font-weight:600;line-height:20px;color:#ffffff;text-decoration:none;border-radius:10px;">{$m[2]}</a></td></tr></table>
HTML, $html);

        // Tone is the tint alone - no edge stripe.
        $tones = [
            'info' => $tint,
            'success' => '#ecfdf5',
            'warning' => '#fffbeb',
            'danger' => '#fef2f2',
        ];
        $html = preg_replace_callback('/\[callout(?:\s+tone="(info|success|warning|danger)")?\](.*?)\[\/callout\]/s', function ($m) use ($tones, $font) {
            $bg = $tones[$m[1] ?: 'info'];

            return <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0;"><tr><td class="ss-callout" style="background:{$bg};border-radius:10px;padding:14px 18px;font-family:{$font};font-size:14px;line-height:22px;color:#2e2944;">{$m[2]}</td></tr></table>
HTML;
        }, $html);

        $html = preg_replace_callback('/\[row\s+label="([^"]*)"\](.*?)\[\/row\]/s', fn ($m) => <<<HTML
<tr><td class="ss-row" style="padding:12px 18px;border-top:1px solid #ece8f6;font-family:{$font};font-size:14px;color:#6b6684;">{$m[1]}</td><td class="ss-row ss-strong" align="right" style="padding:12px 18px;border-top:1px solid #ece8f6;font-family:{$font};font-size:14px;font-weight:600;color:#17112b;text-align:right;">{$m[2]}</td></tr>
HTML, $html);

        $html = preg_replace_callback('/\[stats\](.*?)\[\/stats\]/s', fn ($m) => <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="ss-stats" style="margin:20px 0;border:1px solid #ece8f6;border-radius:10px;border-collapse:separate;overflow:hidden;">{$this->dropFirstBorder($m[1])}</table>
HTML, $html);

        $html = preg_replace_callback('/\[code\](.*?)\[\/code\]/s', fn ($m) => <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;"><tr><td align="center" class="ss-code" style="background:{$tint};border:1px dashed {$accent};border-radius:12px;padding:20px 12px;font-family:{$mono};font-size:34px;font-weight:700;letter-spacing:10px;color:#17112b;">{$m[1]}</td></tr></table>
HTML, $html);

        $html = preg_replace_callback('/\[eyebrow\](.*?)\[\/eyebrow\]/s', fn ($m) => <<<HTML
<p class="ss-eyebrow" style="margin:0 0 10px;font-family:{$font};font-size:13px;font-weight:600;color:{$accent};">{$m[1]}</p>
HTML, $html);

        $html = preg_replace_callback('/\[muted\](.*?)\[\/muted\]/s', fn ($m) => <<<HTML
<p class="ss-muted" style="margin:16px 0 0;font-family:{$font};font-size:13px;line-height:20px;color:#7b7690;">{$m[1]}</p>
HTML, $html);

        return str_replace('[divider]', '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:28px 0;"><tr><td class="ss-divider" style="border-top:1px solid #ece8f6;font-size:0;line-height:0;">&nbsp;</td></tr></table>', $html);
    }

    /** The first stat row sits against the table's own border. */
    protected function dropFirstBorder(string $rows): string
    {
        return preg_replace('/border-top:1px solid #ece8f6;/', '', $rows, 2);
    }

    protected function styleBareTags(string $html, string $accent): string
    {
        $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $styles = [
            'h1' => "margin:0 0 16px;font-family:{$font};font-size:26px;line-height:34px;font-weight:700;color:#17112b;letter-spacing:-0.3px;",
            'h2' => "margin:24px 0 12px;font-family:{$font};font-size:19px;line-height:26px;font-weight:700;color:#17112b;",
            'h3' => "margin:20px 0 8px;font-family:{$font};font-size:16px;line-height:22px;font-weight:600;color:#17112b;",
            'p' => "margin:0 0 16px;font-family:{$font};font-size:15px;line-height:24px;color:#4a4560;",
            'ul' => "margin:0 0 16px;padding-left:22px;font-family:{$font};font-size:15px;line-height:24px;color:#4a4560;",
            'li' => 'margin:0 0 6px;',
            'a' => "color:{$accent};text-decoration:underline;",
        ];

        return (string) preg_replace_callback('/<(h1|h2|h3|p|ul|li|a)(?=[\s>])([^>]*)>/i', function ($m) use ($styles) {
            if (preg_match('/\sstyle\s*=/i', $m[2])) {
                return $m[0];
            }

            $tag = strtolower($m[1]);
            // Links get a class too, so dark mode can lighten the accent.
            $class = $tag === 'a' && ! preg_match('/\sclass\s*=/i', $m[2]) ? ' class="ss-link"' : '';

            return '<'.$m[1].$m[2].$class.' style="'.$styles[$tag].'">';
        }, $html);
    }

    /** Blend two hex colours; $ratio is how much of $with. */
    public static function mix(string $hex, string $with, float $ratio): string
    {
        $a = self::rgb($hex);
        $b = self::rgb($with);
        $out = '';
        foreach ([0, 1, 2] as $i) {
            $out .= str_pad(dechex((int) round($a[$i] * (1 - $ratio) + $b[$i] * $ratio)), 2, '0', STR_PAD_LEFT);
        }

        return '#'.$out;
    }

    protected static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (! preg_match('/^[0-9a-f]{6}$/i', $hex)) {
            $hex = ltrim(MailBranding::DEFAULT_ACCENT, '#');
        }

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
}
