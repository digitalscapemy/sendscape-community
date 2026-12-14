<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Exceptions\SendRejected;
use App\Models\ApiKey;
use App\Models\User;

/**
 * A domain-bound API key may only send from that domain (or a subdomain of
 * it, which resolves to the same verified identity). Enforced in the
 * controllers, not SendCore, so the SMTP relay is untouched.
 */
trait EnforcesKeyDomain
{
    /** @throws SendRejected */
    protected function assertKeyMaySendFrom(?ApiKey $key, User $user, string $from): void
    {
        if (! $key?->domain_id) {
            return;
        }

        // Strict single-mailbox parse, the same one SendCore uses: a lenient
        // parse let 'other@victim.com,me@bound.com' resolve to the bound
        // domain. An unparseable From is refused by SendCore (invalid_from).
        $address = $this->core->parseSender($from)[0];
        if ($address === '') {
            return;
        }

        try {
            $domain = $this->core->resolveVerifiedDomain($user, $address);
        } catch (SendRejected) {
            // Unverified (or sandbox) From: SendCore produces and logs its own verdict.
            return;
        }

        if ($domain->id !== $key->domain_id) {
            throw SendRejected::keyDomainMismatch($key->domain?->domain ?? 'its bound domain');
        }
    }
}
