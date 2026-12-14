<?php

namespace App\Mail;

use App\Mail\Concerns\DescribesRestriction;
use App\Models\AccountRestriction;
use App\Models\User;
use App\Support\DashboardUrl;

/**
 * A rate went over the published limit. Sending CONTINUES; the customer is
 * told what crossed, the numbers and what to fix, while Trust & Safety
 * reviews the account. Sent once per review from
 * SuppressionService::openReview. `always`: someone about to be paused must
 * be told while they can still fix it.
 */
class AccountUnderReview extends PlatformMail
{
    use DescribesRestriction;

    public function __construct(public User $user, public AccountRestriction $restriction) {}

    public function templateKey(): string
    {
        return 'account.review';
    }

    public function templateVars(): array
    {
        $vars = [
            'user_name' => $this->user->name,
            'overview_url' => DashboardUrl::to(),
            'suppressions_url' => DashboardUrl::to('/suppressions'),
            'bounces_url' => DashboardUrl::to('/suppressions?tab=bounced'),
        ] + $this->restrictionVars($this->restriction);

        // Nothing to appeal: sending was never stopped.
        unset($vars['appeal_url']);

        return $vars;
    }
}
