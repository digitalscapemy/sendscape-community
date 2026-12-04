<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * The one path for "this user's SES tenant is ready to send": create the
 * tenant, stamp users.ses_tenant_at, associate the configuration set
 * (stamping users.ses_config_set with its NAME), and give the tenant its own
 * suppression list (stamping users.ses_suppression_scope). Used by domain
 * creation and verification, ses:sync-tenants, ses:setup-config-set and
 * ses:tenants:suppression, so no caller can forget the association that SES
 * requires for a tenant send that carries a configuration set, or leave a
 * new customer on the shared suppression list.
 *
 * Tenants are regional: every method takes the region (null = default) and
 * stamps through User::stampSes().
 */
class TenantProvisioner
{
    public function __construct(protected SesClient $ses) {}

    /**
     * Returns false when tenant features are skipped (no AWS_ACCOUNT_ID).
     * Throws when SES refuses the tenant itself; the configuration-set
     * association is best effort here because a tenant without the set can
     * still send (SendCore then omits ConfigurationSetName for that user).
     */
    public function ensure(User $user, ?string $set = null, ?string $region = null): bool
    {
        $ses = $this->ses->forRegion($region);
        $region = $ses->region();

        if (! $ses->ensureTenant($user->sesTenantName())) {
            return false;
        }

        if (! $user->sesStamps($region)['tenant_at']) {
            $user->stampSes($region, ['tenant_at' => now()]);
        }

        $set ??= config('services.ses.configuration_set');
        if ($set && $user->sesStamps($region)['config_set'] !== $set) {
            try {
                $this->associateConfigSet($user, $set, $region);
            } catch (\Throwable $e) {
                Log::warning('SES configuration set association failed', ['user' => $user->id, 'region' => $region, 'set' => $set, 'error' => $e->getMessage()]);
            }
        }

        // Its own suppression list, so another customer's bounces never block
        // this tenant's recipients (and vice versa). Best effort as well: a
        // refused scope leaves the user on the shared list, which is exactly
        // what they had before.
        if ($user->sesStamps($region)['suppression_scope'] !== 'TENANT') {
            try {
                $this->scopeSuppression($user, 'TENANT', $region);
            } catch (\Throwable $e) {
                Log::warning('SES tenant suppression scope failed', ['user' => $user->id, 'region' => $region, 'error' => $e->getMessage()]);
            }
        }

        return true;
    }

    /** Set the tenant's suppression scope (TENANT|ACCOUNT) + stamp, or throw. False when skipped. */
    public function scopeSuppression(User $user, string $scope, ?string $region = null): bool
    {
        $ses = $this->ses->forRegion($region);

        if (! $ses->putTenantSuppressionAttributes($user->sesTenantName(), $scope)) {
            return false;
        }

        $user->stampSes($ses->region(), ['suppression_scope' => $scope === 'TENANT' ? 'TENANT' : null]);

        return true;
    }

    /** Associate + stamp, or throw. Returns false when skipped (no account id). */
    public function associateConfigSet(User $user, string $set, ?string $region = null): bool
    {
        $ses = $this->ses->forRegion($region);

        if (! $ses->associateConfigSetWithTenant($user->sesTenantName(), $set)) {
            return false;
        }

        $user->stampSes($ses->region(), ['config_set' => $set]);

        return true;
    }
}
