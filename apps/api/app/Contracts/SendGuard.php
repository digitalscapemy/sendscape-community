<?php

namespace App\Contracts;

use App\Exceptions\DomainRefused;
use App\Exceptions\SendRejected;
use App\Models\Domain;
use App\Models\User;

/**
 * Content and sender checks every front door (API, SMTP, MCP, batch,
 * broadcasts, automations, domain add/verify) runs before mail leaves.
 *
 * Core binds a guard that lets everything through: the instance owner is
 * the sender. Cloud binds its anti-phishing rails, which refuse and pause
 * the account on a hit.
 */
interface SendGuard
{
    /**
     * A rendered message about to be sent.
     *
     * @param  array<string, mixed>  $context  small, e.g. ['channel' => 'api']
     *
     * @throws SendRejected
     */
    public function assertSendable(User $user, string $from, ?string $fromName, ?string $subject, ?string $html, ?string $text, array $context = []): void;

    /**
     * Raw MIME (SMTP relay, raw API sends).
     *
     * @param  array<string, mixed>  $context
     *
     * @throws SendRejected
     */
    public function assertRawSendable(User $user, string $from, string $raw, array $context = []): void;

    /**
     * The sender identity alone: a broadcast fan-out whose content was already
     * checked once for the whole send (BroadcastPreflight).
     *
     * @param  array<string, mixed>  $context
     *
     * @throws SendRejected
     */
    public function assertSender(User $user, string $from, ?string $fromName, array $context = []): void;

    /**
     * A sending domain being added or verified. May refuse, or let it in and
     * hold it (Cloud: a brand-named domain verifies but cannot send).
     *
     * @throws DomainRefused
     */
    public function assertDomain(User $owner, string $domain): void;

    /**
     * Extra state the guard holds about a domain, shown on the domain list
     * (Cloud: brand verification). Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function presentDomain(Domain $domain): ?array;
}
