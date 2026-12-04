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

        try {
            $domain = $this->core->resolveVerifiedDomain($user, $this->core->parseAddress($from)[0]);
        } catch (SendRejected) {
            // Unverified (or sandbox) From: SendCore produces and logs its own verdict.
            return;
        }

        if ($domain->id !== $key->domain_id) {
            throw SendRejected::keyDomainMismatch($key->domain?->domain ?? 'its bound domain');
        }
    }
}
