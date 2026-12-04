<?php

namespace App\Services;

use App\Mail\Transport\Capability;
use App\Mail\Transport\MailTransport;
use App\Models\Domain;
use Illuminate\Support\Facades\Log;

/**
 * Removing a domain from SES, safely. Extracted from DomainController::destroy
 * so account deletion reuses these guards instead of a copy that can drift -
 * the sharing check is what stops one customer's removal from tearing down
 * another customer's verified sending.
 */
class DomainTeardown
{
    public function __construct(protected MailTransport $ses) {}

    /**
     * Detach the identity from this user's SES tenant, and delete the identity
     * itself only when no other row still references that domain.
     *
     * Does NOT delete the row - the caller decides between a soft delete (the
     * customer removing one domain) and a force delete (account purge).
     */
    public function remove(Domain $domain, string $tenantName): void
    {
        // The SES identity is account-wide and may be referenced by other
        // accounts' rows for the same domain. Identities are per REGION: a row
        // for the same name in another region is a different identity.
        $others = Domain::where('domain', $domain->domain)
            ->where('region', $domain->region)
            ->where('id', '!=', $domain->id)
            ->with('user')
            ->get();

        // Whether the identity goes with this row (one domain, one account):
        //  - the verified OWNER leaving always deletes it. Other rows can only
        //    be unverified ("claimed") ones, and keeping the identity would let
        //    the next of them flip to verified on the owner's DKIM without ever
        //    touching DNS. Deleted, they re-create it on their next check with
        //    fresh keys and must prove DNS control themselves.
        //  - an unverified row leaving deletes it only when it is the last
        //    reference, so a stranger cannot add + delete to reset the DKIM of
        //    the real owner who is still mid-setup (or already verified).
        //  - a SOFT-DELETED row (account purge walks withTrashed) was already
        //    torn down when it was removed, but keeps its stale 'verified'
        //    status. By now someone else may have re-added and verified the
        //    domain with fresh DKIM, so it only deletes as the last reference -
        //    never as the "owner" - or purging an old account kills the new
        //    owner's live sending.
        $deleteIdentity = $others->isEmpty()
            || (! $domain->trashed() && $domain->verification_status === 'verified');

        $ses = $this->ses->forRegion($domain->region);
        $tenants = $ses instanceof SesClient && $ses->supports(Capability::TENANTS);

        // Detach the identity from THIS user's tenant regardless of sharing -
        // the association is tenant-scoped. Always attempted, not only when
        // our ses_tenant_at stamp is set: SES can hold an association we never
        // stamped, and an identity with one cannot be deleted - that is how
        // news.acme-events.com survived as an orphan that swallowed every bounce
        // and delivery event for 3,500 sends (found 2026-09-09). The call
        // tolerates "never associated". Best effort: a failure must not block
        // the customer from removing their domain.
        if ($tenants) {
            try {
                $ses->dissociateIdentityFromTenant($tenantName, $domain->domain);
            } catch (\Throwable $e) {
                Log::warning('SES tenant dissociation failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
            }
        }

        if (! $deleteIdentity) {
            return;
        }

        // SES refuses to delete an identity a tenant still holds, and rows
        // created before claimed adds stopped associating (2026-11-01) may be
        // associated with their own account's tenant. Detach them, and clear
        // their stamps so verify() re-wires the re-created identity.
        foreach ($others as $other) {
            if ($tenants && $other->user) {
                try {
                    $ses->dissociateIdentityFromTenant($other->user->sesTenantName(), $domain->domain);
                } catch (\Throwable $e) {
                    Log::warning('SES tenant dissociation failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
                }
            }

            $other->forceFill([
                'ses_notifications_at' => null,
                'ses_tenant_at' => null,
            ])->save();
        }

        $ses->deleteEmailIdentity($domain->domain);
    }
}
