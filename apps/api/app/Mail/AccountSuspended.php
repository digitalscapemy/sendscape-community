<?php

namespace App\Mail;

use App\Mail\Concerns\DescribesRestriction;
use App\Models\AccountRestriction;
use App\Models\User;
use App\Services\DomainLifecycle;
use App\Services\SuspendedDomainRelease;
use App\Support\DashboardUrl;
use Illuminate\Support\Carbon;

/** The account was suspended. Always sent; carries the reason and the appeal link. */
class AccountSuspended extends PlatformMail
{
    use DescribesRestriction;

    public function __construct(public User $user, public AccountRestriction $restriction) {}

    public function templateKey(): string
    {
        return 'account.suspended';
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'login_url' => DashboardUrl::public('/login'),
            'domain_release_on' => $this->domainReleaseOn(),
            'domain_release_days' => (string) DomainLifecycle::suspendedReleaseDays(),
        ] + $this->restrictionVars($this->restriction);
    }

    /**
     * When the account's domains leave SES unless an appeal is opened first
     * (domains:release-suspended). Empty when the sweep is off or the account
     * has no domains, so the template hides the line.
     */
    protected function domainReleaseOn(): string
    {
        $status = SuspendedDomainRelease::status($this->user);

        if (! $status || $status['pending'] === 0) {
            return '';
        }

        return $this->user->formatForUser(Carbon::parse($status['release_at']), 'j M Y');
    }
}
