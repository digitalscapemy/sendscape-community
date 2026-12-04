<?php

namespace App\Mail;

use App\Models\User;
use App\Support\Policies;

/** Legal notice: a policy changed. Always sent, to every customer. */
class PolicyUpdated extends PlatformMail
{
    public function __construct(public User $user, public string $policy, public string $summary) {}

    public function templateKey(): string
    {
        return 'policy.updated';
    }

    public function templateVars(): array
    {
        $p = Policies::get($this->policy);

        return [
            'user_name' => $this->user->name,
            'policy_name' => $p['name'],
            'version' => $p['version'],
            'effective_date' => date('j M Y', strtotime($p['version'])),
            'summary' => $this->summary,
            'policy_url' => $p['url'],
        ];
    }
}
