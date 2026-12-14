<?php

namespace App\Support;

/**
 * The whole permission model, in one map.
 *
 * Deliberately not Gates or Policies: four roles and twelve abilities fit on a
 * screen, and this file answers "what can a member actually do?" on its own.
 * Same taste as App\Support\Plans.
 */
class Roles
{
    public const OWNER = 'owner';

    public const ADMIN = 'admin';

    public const MEMBER = 'member';

    public const VIEWER = 'viewer';

    /**
     * Roles an invitation may grant.
     *
     * OWNER is absent by construction: there is exactly one owner and it is
     * the account itself. This constant is also the PHASE GATE - phase one
     * ships [VIEWER] only, so the entire write surface for non-owners stays
     * dark while the resolver and the account sweep get production exercise
     * under the weakest possible role. Widening it is the whole of phase two.
     */
    public const ASSIGNABLE = [self::VIEWER];

    /** Every role that exists, for validation of stored values. */
    public const ALL = [self::OWNER, self::ADMIN, self::MEMBER, self::VIEWER];

    /** Most- to least-privileged. Drives "you cannot grant above your own rank". */
    public const RANK = [
        self::OWNER => 3,
        self::ADMIN => 2,
        self::MEMBER => 1,
        self::VIEWER => 0,
    ];

    /**
     * ability => roles holding it. An unknown ability grants nobody.
     *
     * Two exclusions are deliberate and worth keeping:
     *   - viewer has no contacts.read, which is what makes the role safe to
     *     hand to an outside contractor or an agency client.
     *   - member has no keys.*, because an API key sends as the account
     *     forever and survives its creator's removal.
     */
    protected const ABILITIES = [
        'account.read' => [self::OWNER, self::ADMIN, self::MEMBER, self::VIEWER],
        'domains.write' => [self::OWNER, self::ADMIN],
        // Confirming an announced policy change binds the account, so only the
        // people who can agree to the policies (adding a domain) may do it.
        'policies.acknowledge' => [self::OWNER, self::ADMIN],
        'keys.read' => [self::OWNER, self::ADMIN],
        'keys.write' => [self::OWNER, self::ADMIN],
        // An endpoint receives the account's mail events forever and survives
        // its creator's removal - the keys.* argument, so owner/admin only.
        'webhooks.read' => [self::OWNER, self::ADMIN],
        'webhooks.write' => [self::OWNER, self::ADMIN],
        'suppressions.write' => [self::OWNER, self::ADMIN, self::MEMBER],
        'contacts.read' => [self::OWNER, self::ADMIN, self::MEMBER],
        // Received mail is other people's message content - same reasoning
        // as contacts.read: not for a viewer.
        'inbound.read' => [self::OWNER, self::ADMIN, self::MEMBER],
        'contacts.write' => [self::OWNER, self::ADMIN, self::MEMBER],
        'broadcasts.write' => [self::OWNER, self::ADMIN, self::MEMBER],
        'automations.write' => [self::OWNER, self::ADMIN, self::MEMBER],
        'team.read' => [self::OWNER, self::ADMIN, self::MEMBER, self::VIEWER],
        'team.manage' => [self::OWNER, self::ADMIN],
        // Only the owner pays. Plans, credits, overage and invoices never
        // leave the person whose card is on file.
        'billing.manage' => [self::OWNER],
        // Renaming the account changes its public URL.
        'account.manage' => [self::OWNER],
        // Arguing for the account to be reinstated is a statement made on its
        // behalf - the people who already answer for its sending setup.
        'appeals.write' => [self::OWNER, self::ADMIN],
    ];

    public static function allows(string $role, string $ability): bool
    {
        return in_array($role, self::ABILITIES[$ability] ?? [], true);
    }

    /**
     * Abilities for a role - shipped to the frontend so the SPA never
     * re-implements this table.
     *
     * @return list<string>
     */
    public static function abilitiesFor(string $role): array
    {
        return array_values(array_keys(array_filter(
            self::ABILITIES,
            fn (array $roles) => in_array($role, $roles, true)
        )));
    }

    /** Can an actor at $actor grant or act on $target? */
    public static function atLeast(string $actor, string $target): bool
    {
        return (self::RANK[$actor] ?? -1) >= (self::RANK[$target] ?? PHP_INT_MAX);
    }
}
