<?php

namespace App\Support;

use App\Models\AccountRestriction;

/**
 * Turns a pause/suspension row into plain language for the customer: what
 * happened, the numbers that triggered it, what to fix, and where the rule
 * is documented. One place, used by the email, the Health page and the
 * appeal form, so all three always say the same thing.
 *
 * Never exposes operator-only evidence (matched tokens, scanner scores,
 * other accounts, the operator's identity).
 */
class RestrictionReasons
{
    public static function explain(AccountRestriction $r): string
    {
        if ($r->type === AccountRestriction::SUSPEND) {
            $why = match ($r->source) {
                SuspensionCategories::PHISHING => 'We found that your account was used for phishing: imitating another company or brand, or trying to get recipients to hand over passwords, payment details or other personal information.',
                SuspensionCategories::SPAM => 'We found that your account was used to send unsolicited email (spam) to people who did not ask to hear from you.',
                SuspensionCategories::FRAUD => 'We found that your account was used for fraud or a scam, or was opened with false or misleading information.',
                SuspensionCategories::AUP_VIOLATION => 'We found that your account was used in a way our Acceptable Use Policy does not allow.',
                SuspensionCategories::REPUTATION => 'Sending on your account was paused '.(($r->details['strike'] ?? null) ?: 'four').' times within 30 days because recipients reported your email as spam, or too many messages bounced. After the third pause the next one suspends the account.',
                default => null,
            };

            $lock = 'Sign-in is limited to account health and appeals, and nothing can be sent until the suspension is lifted.';

            return $why
                ? "Your account was suspended by the Sendscape Trust & Safety team. {$why} {$lock}"
                : "Your account was suspended by the Sendscape Trust & Safety team. {$lock}";
        }

        $d = $r->details ?? [];
        // A review rule reads like the pause rule it shadows.
        $rule = preg_replace('/_(review|severe)$/', '', (string) ($d['rule'] ?? ''));

        return match ($r->source) {
            'reputation' => match ($rule) {
                'window_complaint_rate' => 'Recipients reported your email as spam more often than allowed in the last '.($d['window_hours'] ?? 24).' hours.',
                'lifetime_complaint_rate' => 'Recipients have reported your email as spam more often than allowed across your sending history.',
                'window_bounce_rate' => 'Too many of your recent messages hard-bounced (the address does not exist) in the last '.($d['window_hours'] ?? 24).' hours.',
                'lifetime_bounce_rate' => 'Too many of your messages have hard-bounced (the address does not exist) across your sending history.',
                'complaint_after_flag' => 'A recipient reported as spam a message that our automated phishing check had already flagged.',
                default => 'Your bounce or complaint rate went over the limit.',
            },
            'abuse' => match ($d['kind'] ?? null) {
                'brand_impersonation' => 'Our automated check found that your sending domain, sender name or address imitates a well-known brand. This is treated as possible phishing.',
                'phishing_content' => 'Our automated check found that a message you sent looks like phishing.',
                default => 'Our automated check found content that breaks the Acceptable Use Policy.',
            },
            'ses_tenant' => 'Our email infrastructure provider stopped sending for your account because of its reputation. We paused the account so nothing else is rejected while this is reviewed.',
            'manual' => 'The Sendscape Trust & Safety team paused sending on your account.',
            default => 'Sending was paused on your account.',
        };
    }

    /**
     * The numbers behind an automatic reputation pause, as display lines.
     *
     * @return list<array{label: string, value: string, limit: ?string}>
     */
    public static function metrics(AccountRestriction $r): array
    {
        $d = $r->details ?? [];
        if ($r->source !== 'reputation' || ! isset($d['rate'])) {
            return [];
        }

        $isComplaint = str_contains((string) ($d['rule'] ?? ''), 'complaint');
        $window = str_starts_with((string) ($d['rule'] ?? ''), 'window') ? 'last '.($d['window_hours'] ?? 24).'h' : 'all time';

        $out = [[
            'label' => ($isComplaint ? 'Complaint rate' : 'Hard-bounce rate')." ({$window})",
            'value' => self::pct((float) $d['rate']),
            'limit' => isset($d['limit']) ? self::pct((float) $d['limit']) : null,
        ]];

        if (isset($d['sent'])) {
            $out[] = ['label' => 'Messages counted', 'value' => number_format((int) $d['sent']), 'limit' => null];
        }
        if ($isComplaint && isset($d['complaints'])) {
            $out[] = ['label' => 'Spam complaints', 'value' => number_format((int) $d['complaints']), 'limit' => null];
        }
        if (! $isComplaint && isset($d['bounces'])) {
            $out[] = ['label' => 'Hard bounces', 'value' => number_format((int) $d['bounces']), 'limit' => null];
        }

        return $out;
    }

    /** @return list<string> */
    public static function fixSteps(AccountRestriction $r): array
    {
        $d = $r->details ?? [];
        $rule = (string) ($d['rule'] ?? '');

        if ($r->type === AccountRestriction::SUSPEND) {
            return match ($r->source) {
                SuspensionCategories::PHISHING => [
                    'Make sure your domains, sender names and messages do not imitate another company or brand.',
                    'Remove any link that asks recipients to sign in, pay or "verify" an account on another site.',
                    'If your account or website was compromised, say so in your appeal and explain what you have secured.',
                    'Submit an appeal explaining who you are, what you send and who receives it.',
                ],
                SuspensionCategories::SPAM => [
                    'Stop sending to anyone who did not explicitly ask to hear from you.',
                    'Delete purchased, rented, scraped or old lists entirely.',
                    'Submit an appeal with proof of how your recipients opted in (sign-up form, date, double opt-in).',
                ],
                SuspensionCategories::REPUTATION => [
                    'Stop sending to anyone who did not explicitly ask to hear from you, and delete purchased, rented, scraped or old lists.',
                    'Remove every address that has bounced (see Suppressions) and validate new sign-ups.',
                    'Use double opt-in and make the unsubscribe link easy to find.',
                    'Submit an appeal explaining what you changed so the same list problem does not happen again.',
                ],
                SuspensionCategories::FRAUD => [
                    'Submit an appeal with accurate details of who you are and what your business does.',
                    'Include anything that confirms your identity or business (website, company registration).',
                    'If someone else used your account, say so and explain how you have secured it.',
                ],
                default => [
                    'Read the reason above and the Acceptable Use Policy.',
                    'Submit an appeal explaining what happened and what you have changed.',
                    'Include proof of how your recipients opted in, if the suspension relates to sending.',
                ],
            };
        }

        return match (true) {
            $r->source === 'reputation' && str_contains($rule, 'complaint') => [
                'Stop sending to anyone who did not explicitly ask to hear from you.',
                'Remove purchased, rented, scraped or old lists entirely.',
                'Make the unsubscribe link easy to find, and honour it immediately.',
                'Make sure your sender name and subject clearly say who you are.',
                'Use double opt-in (a confirmation email) on every sign-up form.',
            ],
            $r->source === 'reputation' => [
                'Remove every address that has already bounced (see Suppressions).',
                'Validate addresses at sign-up and remove typos (gmial.com, hotmial.com).',
                'Do not send to lists older than 12 months without re-confirming them.',
                'Never import purchased, rented or scraped lists.',
            ],
            $r->source === 'abuse' => [
                'Make sure your domain, sender name and content do not imitate another company or brand.',
                'Remove any links that ask recipients to sign in, pay or "verify" an account on a third-party site.',
                'Explain in your appeal who you are, what the message was for, and who received it.',
            ],
            $r->source === 'ses_tenant' => [
                'Review your recent bounces and complaints on the Health page.',
                'Clean your list as described in the Sending Rules.',
                'Submit an appeal so we can review the account with our provider.',
            ],
            default => [
                'Review the Acceptable Use Policy and the Sending Rules.',
                'Submit an appeal describing what you have changed.',
            ],
        };
    }

    public static function docsUrl(AccountRestriction $r): string
    {
        $d = $r->details ?? [];
        $rule = (string) ($d['rule'] ?? '');

        if ($r->type === AccountRestriction::SUSPEND) {
            return match ($r->source) {
                SuspensionCategories::PHISHING, SuspensionCategories::FRAUD, SuspensionCategories::AUP_VIOLATION => DashboardUrl::public('/policies/acceptable-use#prohibited'),
                SuspensionCategories::SPAM => DashboardUrl::public('/policies/acceptable-use#consent'),
                SuspensionCategories::REPUTATION => DashboardUrl::public('/policies/sending-health'),
                default => DashboardUrl::public('/policies/enforcement'),
            };
        }

        return match (true) {
            $r->source === 'reputation' && str_contains($rule, 'complaint') => DashboardUrl::public('/policies/sending-health#complaint-rate'),
            $r->source === 'reputation' => DashboardUrl::public('/policies/sending-health#bounce-rate'),
            $r->source === 'abuse' => DashboardUrl::public('/policies/acceptable-use#prohibited'),
            default => DashboardUrl::public('/policies/enforcement'),
        };
    }

    /** Nobody appeals an account deletion, nor a review (sending never stopped). */
    public static function appealable(AccountRestriction $r): bool
    {
        return $r->source !== 'account_deleted' && $r->type !== AccountRestriction::REVIEW;
    }

    private static function pct(float $percent): string
    {
        // Details store the rate already multiplied by 100.
        return rtrim(rtrim(number_format($percent, 2), '0'), '.').'%';
    }
}
