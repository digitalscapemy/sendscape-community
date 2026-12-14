<?php

namespace App\Support;

use App\Contracts\SendGuard;
use App\Models\Domain;
use App\Models\User;

/** Community default: the instance owner vouches for what is sent. */
class OpenSendGuard implements SendGuard
{
    public function assertSendable(User $user, string $from, ?string $fromName, ?string $subject, ?string $html, ?string $text, array $context = []): void {}

    public function assertRawSendable(User $user, string $from, string $raw, array $context = []): void {}

    public function assertSender(User $user, string $from, ?string $fromName, array $context = []): void {}

    public function assertDomain(User $owner, string $domain): void {}

    public function presentDomain(Domain $domain): ?array
    {
        return null;
    }
}
