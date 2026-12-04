<?php

namespace App\Services;

use App\Models\BannedEmail;
use App\Models\User;

/**
 * Permanent signup bans. The one place that knows how an address is
 * normalised and hashed, so the register form, the Google callback, the
 * password-reset path and the operator panel can never disagree about
 * whether two spellings are "the same person".
 *
 * Normalisation is deliberately a little aggressive - a ban that one `+tag`
 * walks around is not a ban:
 *  - trim + lowercase;
 *  - drop a `+suffix` from the local part (every major provider ignores it);
 *  - Gmail only: drop dots from the local part and fold googlemail.com into
 *    gmail.com, since Gmail delivers all of those to one mailbox.
 */
class EmailBans
{
    private const GMAIL_DOMAINS = ['gmail.com', 'googlemail.com'];

    public static function normalize(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = mb_strrpos($email, '@');

        if ($at === false) {
            return $email;
        }

        $local = mb_substr($email, 0, $at);
        $domain = mb_substr($email, $at + 1);

        $plus = mb_strpos($local, '+');
        if ($plus !== false) {
            $local = mb_substr($local, 0, $plus);
        }

        if (in_array($domain, self::GMAIL_DOMAINS, true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local.'@'.$domain;
    }

    public static function hash(string $email): string
    {
        return hash('sha256', static::normalize($email));
    }

    /** jo***@gmail.com - enough for an operator to recognise, not to recover. */
    public static function hint(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = mb_strrpos($email, '@');

        if ($at === false) {
            return '***';
        }

        $local = mb_substr($email, 0, $at);

        return mb_substr($local, 0, min(2, mb_strlen($local))).'***'.mb_substr($email, $at);
    }

    public function isBanned(?string $email): bool
    {
        if (! is_string($email) || trim($email) === '') {
            return false;
        }

        return BannedEmail::where('email_hash', static::hash($email))->exists();
    }

    /** Idempotent: banning an already-banned address returns the existing row. */
    public function ban(string $email, ?string $reason = null, ?User $actor = null): BannedEmail
    {
        $existing = BannedEmail::where('email_hash', static::hash($email))->first();

        if ($existing) {
            return $existing;
        }

        $ban = new BannedEmail;
        $ban->forceFill([
            'email_hash' => static::hash($email),
            'email_hint' => static::hint($email),
            'reason' => $reason,
            'banned_by' => $actor?->id,
        ])->save();

        return $ban;
    }

    public function unban(BannedEmail $ban): void
    {
        $ban->delete();
    }
}
