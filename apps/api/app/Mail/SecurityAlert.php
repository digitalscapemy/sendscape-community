<?php

namespace App\Mail;

use App\Models\User;
use App\Support\DashboardUrl;

/**
 * One Mailable for every security event. They share a shape - what happened,
 * when, from where, and "wasn't you? change your password" - so five classes
 * would be five copies of the same paragraph.
 *
 * $event is the catalogue key (security.*), so the subject map below and
 * config/notifications.php cannot drift apart silently: an unmapped key throws.
 */
class SecurityAlert extends PlatformMail
{
    /** @param array<string, string|null> $context */
    public function __construct(
        public User $user,
        public string $event,
        public array $context = [],
    ) {}

    /** The event key IS the template key (security.password_changed, ...). */
    public function templateKey(): string
    {
        return $this->event;
    }

    public function templateVars(): array
    {
        return [
            'user_name' => $this->user->name,
            'label' => $this->context['label'] ?? null,
            'ip' => $this->context['ip'] ?? null,
            'device' => $this->context['device'] ?? null,
            'mcp_apps' => $this->context['mcp_apps'] ?? null,
            'happened_at' => $this->user->formatForUser(now(), 'd/m/Y H:i').' ('.$this->user->displayTimezone().')',
            'profile_url' => DashboardUrl::to('/profile'),
        ];
    }
}
