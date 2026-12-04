<?php

namespace App\Support;

use App\Models\Domain;
use App\Services\DnsLookup;

/**
 * Who really controls a domain two accounts both added.
 *
 * An SES identity is account-wide, so every account that adds a domain gets
 * the SAME DKIM records, and the identity turns verified for all of them the
 * moment the real owner publishes those records. Without this, whichever row
 * happened to be checked first won the verified slot - usually the OLDER row,
 * i.e. a squatter who added the name before the owner did.
 *
 * So while another account holds an unverified row for the same domain (the
 * domain is CONTESTED), a row may only become verified once
 * `_sendscape.<domain>` TXT carries this row's own token - something only
 * the DNS owner can publish. An uncontested domain verifies on DKIM alone,
 * exactly as before, and a row that is already verified is never re-gated.
 */
class DomainOwnership
{
    public const PREFIX = '_sendscape';

    public const VALUE_PREFIX = 'sendscape-verify=';

    public static function host(Domain $domain): string
    {
        return self::PREFIX.'.'.$domain->domain;
    }

    /** @return array{name: string, type: string, value: string} */
    public static function record(Domain $domain): array
    {
        return [
            'name' => self::host($domain),
            'type' => 'TXT',
            'value' => self::VALUE_PREFIX.self::token($domain),
        ];
    }

    /** Another account holds a live, unverified row for this domain. */
    public static function contested(Domain $domain): bool
    {
        return Domain::where('domain', $domain->domain)
            ->where('id', '!=', $domain->id)
            ->where('user_id', '!=', $domain->user_id)
            ->where('verification_status', '!=', 'verified')
            ->exists();
    }

    /** Proof is needed before this row may turn verified. */
    public static function required(Domain $domain): bool
    {
        return $domain->verification_status !== 'verified' && self::contested($domain);
    }

    /** This row's token is published in DNS. */
    public static function proven(Domain $domain): bool
    {
        $expected = self::VALUE_PREFIX.self::token($domain);

        foreach (app(DnsLookup::class)->txt(self::host($domain)) as $value) {
            if (trim($value, " \"") === $expected) {
                return true;
            }
        }

        return false;
    }

    /** May SES's "verified" be applied to this row right now? */
    public static function mayVerify(Domain $domain): bool
    {
        return ! self::required($domain) || self::proven($domain);
    }

    /** The row's token, minted on first use for rows that predate it. */
    public static function token(Domain $domain): string
    {
        if (! $domain->ownership_token) {
            $domain->forceFill(['ownership_token' => bin2hex(random_bytes(16))])->saveQuietly();
        }

        return $domain->ownership_token;
    }
}
