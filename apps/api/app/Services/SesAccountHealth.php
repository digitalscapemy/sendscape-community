<?php

namespace App\Services;

use App\Models\SesAccount;
use App\Support\SesRegions;
use Aws\Exception\AwsException;

/**
 * Asks AWS, region by region, how an SES account stands: HEALTHY, PROBATION
 * or SHUTDOWN, production access, sending on/off and the quota. What the
 * Superadmin > SES accounts page shows, and how a new account's keys are
 * tested before anything relies on them.
 */
class SesAccountHealth
{
    public function __construct(protected SesClient $ses) {}

    /** @return array<string, array<string, mixed>> region => snapshot or {error} */
    public function check(SesAccount $account): array
    {
        $client = $this->ses->forAccount($account);
        $out = [];

        foreach ($this->regions() as $region) {
            try {
                $out[$region] = ['ok' => true] + $client->forRegion($region)->accountSnapshot();
            } catch (AwsException $e) {
                $out[$region] = ['ok' => false, 'error' => $e->getAwsErrorCode() ?: 'aws_error', 'message' => $e->getAwsErrorMessage() ?: $e->getMessage()];
            } catch (\Throwable $e) {
                $out[$region] = ['ok' => false, 'error' => 'unreachable', 'message' => $e->getMessage()];
            }
        }

        $account->forceFill(['last_check' => $out, 'last_checked_at' => now()])->save();

        return $out;
    }

    /** @return list<string> The default region first, then every registered one. */
    protected function regions(): array
    {
        return array_values(array_unique(array_merge([SesRegions::default()], array_keys(SesRegions::all()))));
    }
}
