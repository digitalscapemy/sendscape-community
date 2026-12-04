<?php

namespace App\Services;

use App\Models\BlockedDomain;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The operator's domain blocklists - TWO independent lists in one table,
 * told apart by `kind`:
 *  - KIND_EMAIL   refuses signup addresses (ali@lovie.me, ali@mail.lovie.me);
 *  - KIND_SENDING refuses sending domains (lovie.me, x.lovie.me).
 * Blocking one never blocks the other: a company can be refused as a sender
 * while its staff may still sign up, and vice versa.
 *
 * One entry covers the domain and every subdomain under it - abusers rotate
 * subdomains precisely because a flat list would not catch them.
 *
 * Email entries are enforced at signup (register form + Google); sending
 * entries when a sending domain is added or verified (DomainManager).
 * Accounts that already exist are NOT touched by a block; matchingUsers() is
 * how the operator finds them.
 */
class DomainBlocklist
{
    public const KIND_EMAIL = 'email';

    public const KIND_SENDING = 'sending';

    public const KINDS = [self::KIND_EMAIL, self::KIND_SENDING];

    /** Accepts what an operator is likely to paste: URLs, "@x", "*.x". */
    public static function normalize(string $domain): string
    {
        $domain = mb_strtolower(trim($domain));
        $domain = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $domain);
        $domain = preg_replace('#[/?\#:].*$#', '', $domain);

        if (($at = mb_strrpos($domain, '@')) !== false) {
            $domain = mb_substr($domain, $at + 1);
        }

        $domain = preg_replace('#^\*?\.#', '', $domain);

        return rtrim($domain, '.');
    }

    public static function isValid(string $normalized): bool
    {
        // At least two labels: blocking a bare TLD ("me") is never intended.
        return (bool) preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $normalized);
    }

    /** mail.x.lovie.me -> [mail.x.lovie.me, x.lovie.me, lovie.me] (never the bare TLD). */
    public static function candidates(string $domain): array
    {
        $labels = explode('.', static::normalize($domain));
        $out = [];

        for ($i = 0; $i < count($labels) - 1; $i++) {
            $out[] = implode('.', array_slice($labels, $i));
        }

        return $out;
    }

    public function match(?string $domain, string $kind = self::KIND_SENDING): ?BlockedDomain
    {
        if (! is_string($domain) || trim($domain) === '') {
            return null;
        }

        $candidates = static::candidates($domain);

        return $candidates
            ? BlockedDomain::where('kind', $kind)->whereIn('domain', $candidates)->first()
            : null;
    }

    /** Is this SENDING domain (or a parent of it) blocked? */
    public function isBlocked(?string $domain): bool
    {
        return $this->match($domain, self::KIND_SENDING) !== null;
    }

    /** Is this signup ADDRESS under a blocked email domain? */
    public function isBlockedEmail(?string $email): bool
    {
        $at = mb_strrpos((string) $email, '@');

        return $at !== false && $this->match(mb_substr((string) $email, $at + 1), self::KIND_EMAIL) !== null;
    }

    /** Idempotent per kind: blocking an already-blocked domain returns the existing row. */
    public function block(string $domain, string $kind = self::KIND_SENDING, ?string $reason = null, ?User $actor = null): BlockedDomain
    {
        $domain = static::normalize($domain);

        $row = BlockedDomain::where('kind', $kind)->where('domain', $domain)->first() ?? new BlockedDomain;

        if (! $row->exists) {
            $row->forceFill(['kind' => $kind, 'domain' => $domain, 'reason' => $reason, 'blocked_by' => $actor?->id])->save();
        }

        return $row;
    }

    /**
     * Live accounts already caught by an entry: for an email entry, signed up
     * on an address under it; for a sending entry, holding a (non-deleted)
     * sending domain under it.
     */
    public function matchingUsers(BlockedDomain $entry): Builder
    {
        $d = $entry->domain;
        $query = User::query()->whereNull('purged_at');

        if ($entry->kind === self::KIND_EMAIL) {
            return $query->where(fn (Builder $q) => $q
                ->whereRaw('lower(email) like ?', ['%@'.$d])
                ->orWhereRaw('lower(email) like ?', ['%.'.$d]));
        }

        return $query->whereHas('domains', fn (Builder $dq) => $dq
            ->where(fn (Builder $w) => $w->where('domain', $d)->orWhere('domain', 'like', '%.'.$d)));
    }
}
