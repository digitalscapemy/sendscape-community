<?php

namespace App\Support;

use App\Contracts\QuotaPolicy;
use App\Contracts\SendGuard;
use App\Exceptions\SendRejected;
use App\Models\Broadcast;
use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\User;
use App\Services\SendCore;

/**
 * The send-click rails, in one place, so the dashboard "Send now", "Schedule"
 * and the minute-by-minute dispatcher that later starts a scheduled broadcast
 * refuse for exactly the same reasons with exactly the same words. Every
 * message is written for the customer: it lands in a 4xx body today and in
 * `broadcasts.error` + a notification mail when the dispatcher finds it.
 */
final class BroadcastPreflight
{
    private function __construct(
        public readonly bool $ok,
        public readonly int $status,
        public readonly ?string $message,
        public readonly ?Domain $domain,
    ) {}

    public static function run(User $user, Broadcast $broadcast, SendCore $core): self
    {
        if (! $user->isActive()) {
            return self::fail(403, 'Your account is paused. Contact support.');
        }

        if ($missing = self::composableError($broadcast)) {
            return self::fail(422, $missing);
        }

        // Over-cap rail: per-contact pricing is meaningless if an over-limit
        // account (e.g. after a downgrade) can keep blasting its full list.
        $contactCount = $user->contacts()->count();
        if ($contactCount > $user->contact_limit) {
            return self::fail(422, "You have {$contactCount} contacts but your plan allows {$user->contact_limit}. Upgrade your marketing plan or remove contacts to send.");
        }

        // The from-domain must resolve through the same subdomain-walking
        // logic as transactional sends.
        try {
            $domain = $core->resolveVerifiedDomain($user, $broadcast->from_address);
        } catch (SendRejected $e) {
            return self::fail(422, $e->getMessage());
        }

        // Anti-phishing, ONCE per broadcast on the template (the fan-out only
        // re-checks the sender). A hit refuses the send (SendGuard).
        try {
            app(SendGuard::class)->assertSendable($user, $broadcast->from_address, $broadcast->from_name, $broadcast->subject, $broadcast->html, null, ['channel' => 'broadcast', 'broadcast_id' => $broadcast->id]);
        } catch (SendRejected $e) {
            return self::fail($e->status, $e->getMessage());
        }

        // A malformed audience (a segment whose rules no longer validate) is a
        // refusal in words, never an exception - the dispatcher must be able
        // to mark the row failed and move on.
        try {
            $audience = $broadcast->audienceQuery()->count();
        } catch (\Throwable) {
            return self::fail(422, "This broadcast's segment rules are invalid. Edit the segment and try again.");
        }
        if ($audience === 0) {
            return self::fail(422, 'This broadcast has no subscribed recipients.');
        }

        // Monthly marketing send cap (Cloud's free tier) - checked up front
        // for a clear refusal (and re-checked per send in the job).
        $cap = app(QuotaPolicy::class)->marketingSendCap($user);
        if ($cap !== null) {
            $used = QuotaCounter::currentMarketingMonthCount($user);
            if ($used + $audience > $cap) {
                $left = max(0, $cap - $used);

                return self::fail(422, "The free marketing plan sends up to {$cap} broadcast emails per month. You have {$left} left this month but this broadcast needs {$audience}. Upgrade for unlimited sending.");
            }
        }

        return new self(true, 200, null, $domain);
    }

    /** The precondition preview/test share with send: something to render. */
    public static function composableError(Broadcast $broadcast): ?string
    {
        if (! $broadcast->from_address || ! $broadcast->subject || ! trim((string) $broadcast->html)) {
            return 'Add a from address, subject, and content before sending.';
        }

        return null;
    }

    private static function fail(int $status, string $message): self
    {
        return new self(false, $status, $message, null);
    }
}
