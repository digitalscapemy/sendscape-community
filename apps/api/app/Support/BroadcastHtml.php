<?php

namespace App\Support;

/**
 * Finalizes broadcast HTML per recipient: renders the merge tags (including
 * {{unsubscribe_url}}, in one pass with MergeTags), wraps rich-editor output
 * in a minimal email-safe shell, and guarantees an unsubscribe footer exists
 * (legally required for marketing mail).
 */
class BroadcastHtml
{
    public const UNSUBSCRIBE_PLACEHOLDER = '{{unsubscribe_url}}';

    /**
     * The unsubscribe token a TEST send carries. A real contact's token must
     * never be mailed to a tester - one click would unsubscribe that contact -
     * so tests link to a token no contact can own (real tokens are 40 random
     * characters); the frontend explains it, the API 404s it.
     */
    public const TEST_UNSUBSCRIBE_TOKEN = 'test';

    /**
     * @param  string  $html  the customer-authored content
     * @param  string  $mode  rich|html - rich output gets the 600px shell, raw html passes through
     * @param  string  $unsubscribeUrl  this recipient's frontend unsubscribe page URL
     * @param  bool  $freeTier  free marketing plan => "Sent with Sendscape" branding line
     * @param  array<string, string|null>  $mergeValues  from MergeTags::valuesFor(); unsubscribe_url is always set here
     */
    public static function finalize(string $html, string $mode, string $unsubscribeUrl, bool $freeTier, array $mergeValues = []): string
    {
        // Any spelling the tag engine accepts ({{ unsubscribe_url }}, with a
        // fallback...) counts as "the author placed the link themselves".
        $hasPlaceholder = in_array('unsubscribe_url', MergeTags::tags($html), true);
        $html = MergeTags::render($html, $mergeValues + ['unsubscribe_url' => $unsubscribeUrl], escapeHtml: true);

        if ($mode === 'rich') {
            $html = self::shell($html);
        }

        // Raw-HTML power users may place {{unsubscribe_url}} themselves; only
        // then is the automatic footer omitted (the link still exists).
        if (! $hasPlaceholder) {
            $html .= self::footer($unsubscribeUrl, $freeTier);
        } elseif ($freeTier) {
            $html .= self::branding();
        }

        return $html;
    }

    /**
     * The same document as finalize() with the merge tags LEFT IN, for the
     * send plane: the Lambda sender renders it per recipient with the JS
     * port of MergeTags (infra/send-plane/src/mergetags.mjs). The footer's
     * link is the {{unsubscribe_url}} tag itself, so
     *   MergeTags::render(template(...), values + unsubscribe_url, true)
     * equals finalize(...) byte for byte - BroadcastTemplateParityTest pins it.
     * Shell and footer contain no other tag, so rendering after wrapping
     * changes nothing.
     */
    public static function template(string $html, string $mode, bool $freeTier): string
    {
        $hasPlaceholder = in_array('unsubscribe_url', MergeTags::tags($html), true);

        if ($mode === 'rich') {
            $html = self::shell($html);
        }

        if (! $hasPlaceholder) {
            $html .= self::footer(self::UNSUBSCRIBE_PLACEHOLDER, $freeTier);
        } elseif ($freeTier) {
            $html .= self::branding();
        }

        return $html;
    }

    /**
     * Minimal email-safe wrapper for rich-editor output: centered 600px column,
     * inline styles only (email clients strip <style> blocks unpredictably).
     */
    protected static function shell(string $content): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0;padding:0;background-color:#f6f6f7;">'
            .'<tr><td align="center" style="padding:24px 12px;">'
            .'<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background-color:#ffffff;border-radius:8px;">'
            .'<tr><td style="padding:32px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#1f2937;">'
            .$content
            .'</td></tr></table></td></tr></table>';
    }

    protected static function footer(string $unsubscribeUrl, bool $freeTier): string
    {
        $url = e($unsubscribeUrl);
        $branding = $freeTier ? self::brandingInline() : '';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" '
            .'style="padding:16px 12px 24px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#6b7280;">'
            .'You received this email because you subscribed to this list.<br>'
            ."<a href=\"{$url}\" style=\"color:#6b7280;text-decoration:underline;\">Unsubscribe</a>"
            .$branding
            .'</td></tr></table>';
    }

    protected static function branding(): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" '
            .'style="padding:0 12px 24px;font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#6b7280;">'
            .self::brandingInline()
            .'</td></tr></table>';
    }

    protected static function brandingInline(): string
    {
        $url = e(rtrim(config('app.frontend_url'), '/'));

        return "<br>Sent with <a href=\"{$url}\" style=\"color:#6b7280;text-decoration:underline;\">Sendscape</a>";
    }
}
