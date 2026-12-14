<?php

namespace App\Mail;

use App\Models\User;
use App\Support\Policies;

/**
 * Legal notice: one or more policies changed, in ONE email.
 *
 * Suppressible (users.notify_policy_updates). Whoever turns it off is told by
 * the dashboard notice instead and must acknowledge it - see PolicyNotices.
 */
class PoliciesUpdated extends PlatformMail
{
    /** @param  list<string>  $policies */
    public function __construct(public User $user, public array $policies, public string $summary) {}

    public function templateKey(): string
    {
        return 'policies.updated';
    }

    public function templateVars(): array
    {
        $items = array_map(fn (string $key) => Policies::get($key), $this->policies);

        $names = array_column($items, 'name');
        $joined = count($names) > 1
            ? implode(', ', array_slice($names, 0, -1)).' and '.end($names)
            : ($names[0] ?? 'our policies');

        $list = '<ul>'.implode('', array_map(fn (array $p) => sprintf(
            '<li><a href="%s">%s</a> - effective %s</li>',
            e($p['url']),
            e($p['name']),
            e(date('j M Y', strtotime($p['version']))),
        ), $items)).'</ul>';

        $latest = max(array_column($items, 'version') ?: [date('Y-m-d')]);
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return [
            'user_name' => $this->user->name,
            'policy_names' => 'our '.$joined,
            'policy_list' => $list,
            'effective_date' => date('j M Y', strtotime($latest)),
            'summary' => $this->summary,
            'preferences_url' => $this->user->newsletter_unsubscribe_token
                ? "{$frontend}/email-preferences/{$this->user->newsletter_unsubscribe_token}?topic=policy-updates"
                : "{$frontend}/user/settings",
        ];
    }
}
