<?php

namespace App\Support;

/**
 * Why an account was suspended, as a fixed category (users.suspended_source,
 * copied to account_restrictions.source). The operator's free-text reason
 * stays alongside it; the category is what the code acts on:
 *  - RestrictionReasons picks the customer-facing explanation, fix steps and
 *    policy link from it;
 *  - domains:release-suspended blocklists a released domain only for ABUSE
 *    categories (and for legacy suspensions with no category, which are
 *    treated as abuse because nobody recorded otherwise).
 *
 * Adding a category: add it here, give it copy in RestrictionReasons, and
 * mirror it in frontend src/lib/suspensionCategories.js.
 */
final class SuspensionCategories
{
    public const PHISHING = 'phishing';

    public const SPAM = 'spam';

    public const FRAUD = 'fraud';

    public const AUP_VIOLATION = 'aup_violation';

    public const OTHER = 'other';

    /**
     * Automatic: a fourth reputation pause inside one strike streak
     * (AutoResume). A sending-health problem, not abuse - domains are never
     * blocklisted for it, and the customer appeals as usual.
     */
    public const REPUTATION = 'reputation';

    public const ALL = [self::PHISHING, self::SPAM, self::FRAUD, self::AUP_VIOLATION, self::REPUTATION, self::OTHER];

    /** Abuse: the domain owner is the problem, so their domains are blocked when released. */
    public const ABUSE = [self::PHISHING, self::SPAM, self::FRAUD];

    /** Operator-facing labels (superadmin dropdowns). */
    public const LABELS = [
        self::PHISHING => 'Phishing / brand impersonation',
        self::SPAM => 'Spam / unsolicited email',
        self::FRAUD => 'Fraud / scam',
        self::AUP_VIOLATION => 'Other Acceptable Use violation',
        self::REPUTATION => 'Repeated bounce/complaint pauses',
        self::OTHER => 'Other',
    ];

    /** Unknown (a suspension from before categories existed) counts as abuse. */
    public static function isAbuse(?string $category): bool
    {
        return $category === null || in_array($category, self::ABUSE, true);
    }
}
