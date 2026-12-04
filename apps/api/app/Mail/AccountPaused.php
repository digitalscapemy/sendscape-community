<?php

namespace App\Mail;

use App\Mail\Concerns\DescribesRestriction;
use App\Models\AccountRestriction;
use App\Models\User;
use App\Support\DashboardUrl;

/**
 * Sending has stopped. Flagged `always` in config/notifications.php: a
 * preference that could suppress "your sending has stopped" would be a bug.
 *
 * Sent from RestrictionObserver for EVERY pause - automatic or operator -
 * with the reason, the numbers, what to fix and the appeal button.
 */
class AccountPaused extends PlatformMail
{
    use DescribesRestriction;

    public function __construct(public User $user, public AccountRestriction $restriction) {}

    public function templateKey(): string
    {
        return 'account.paused';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'overview_url' => DashboardUrl::to(),
            'suppressions_url' => DashboardUrl::to('/suppressions'),
        ] + $this->restrictionVars($this->restriction);
    }
}
