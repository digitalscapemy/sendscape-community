<?php

namespace App\Mail\Concerns;

use App\Models\AccountRestriction;
use App\Support\DashboardUrl;
use App\Support\RestrictionReasons;

/**
 * Flat template vars describing a restriction, shared by the paused and
 * suspended emails. Template values are escaped scalars, so lists are
 * spread into numbered vars rendered with {{#if}} blocks.
 */
trait DescribesRestriction
{
    protected function restrictionVars(AccountRestriction $r): array
    {
        $metrics = RestrictionReasons::metrics($r);
        $steps = RestrictionReasons::fixSteps($r);

        $vars = [
            'reason' => (string) ($r->reason ?: RestrictionReasons::explain($r)),
            'explanation' => RestrictionReasons::explain($r),
            'metric_label' => $metrics[0]['label'] ?? '',
            'metric_value' => $metrics[0]['value'] ?? '',
            'metric_limit' => $metrics[0]['limit'] ?? '',
            'appeal_url' => DashboardUrl::to('/appeals/new?restriction='.$r->id),
            'health_url' => DashboardUrl::to('/health'),
            'docs_url' => RestrictionReasons::docsUrl($r),
            'policy_url' => DashboardUrl::public('/policies/enforcement'),
            'restricted_at' => $r->started_at?->format('j M Y, H:i').' ('.config('app.timezone').')',
        ];

        for ($i = 1; $i <= 5; $i++) {
            $vars["fix_{$i}"] = $steps[$i - 1] ?? '';
        }

        return $vars;
    }
}
