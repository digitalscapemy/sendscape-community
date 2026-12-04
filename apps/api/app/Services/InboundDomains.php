<?php

namespace App\Services;

use App\Exceptions\DomainRefused;
use App\Mail\Transport\Capability;
use App\Mail\Transport\Transports;
use App\Models\Domain;
use App\Models\InboundEmail;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Receiving, per domain. Every domain an account holds is switched on, set
 * up and managed independently: its own MX check, its own accepted
 * addresses, its own webhook endpoints. Switching one off never touches
 * another.
 *
 * The MX goes on the ROOT domain (owner decision 2026-10-31), so turning
 * receiving on replaces whatever mailbox provider the domain used before -
 * check() records the foreign MX hosts it still sees so the dashboard can
 * warn before and after.
 */
class InboundDomains
{
    /** Accepted-address list cap per domain. */
    public const MAX_ADDRESSES = 50;

    public function __construct(
        protected SesClient $ses,
        protected DnsLookup $dns,
    ) {}

    protected function inboundSes(): SesClient
    {
        return $this->ses->forRegion(Domain::inboundRegion());
    }

    /**
     * Turn receiving on. The domain must already be verified for sending -
     * that is the proof of DNS control - and no other account may already
     * be receiving for the same name (the MX is domain-wide, so only one
     * account can own its mail).
     */
    public function enable(Domain $domain): Domain
    {
        if (! Transports::supports(Capability::RECEIVING)) {
            throw DomainRefused::inboundUnavailable();
        }

        if (! $domain->isVerified()) {
            throw DomainRefused::inboundNeedsVerifiedDomain();
        }

        $claimed = Domain::where('domain', $domain->domain)
            ->where('id', '!=', $domain->id)
            ->where('inbound_enabled', true)
            ->exists();

        if ($claimed) {
            throw DomainRefused::inboundClaimed();
        }

        $tokens = null;

        if ($domain->needsInboundIdentity()) {
            $identity = $this->inboundSes()->createDomainIdentity($domain->domain);
            $tokens = $identity['tokens'];
        }

        $domain->update([
            'inbound_enabled' => true,
            'inbound_status' => 'pending',
            'inbound_dkim_tokens' => $tokens,
            'inbound_identity_verified' => ! $domain->needsInboundIdentity(),
        ]);

        return $this->check($domain->fresh());
    }

    /**
     * Turn receiving off. Mail already received stays (it is pruned by
     * retention like the send log); new mail to this domain is dropped
     * without a row from the next message on.
     */
    public function disable(Domain $domain): Domain
    {
        $this->teardownIdentity($domain);

        $domain->update([
            'inbound_enabled' => false,
            'inbound_status' => null,
            'inbound_checked_at' => null,
            'inbound_dkim_tokens' => null,
            'inbound_identity_verified' => false,
            'inbound_foreign_mx' => null,
        ]);

        return $domain->fresh();
    }

    /**
     * Re-read DNS (and the inbound-region identity) and store where the
     * domain stands. Never throws: polled by the dashboard and domains:poll.
     */
    public function check(Domain $domain): Domain
    {
        if (! $domain->inbound_enabled) {
            return $domain;
        }

        $identityVerified = (bool) $domain->inbound_identity_verified;

        if ($domain->needsInboundIdentity()) {
            try {
                $status = $this->inboundSes()->getIdentity($domain->domain);
                $identityVerified = $status['verified'];
                $tokens = $status['tokens'] ?: $domain->inbound_dkim_tokens;
            } catch (\Throwable $e) {
                Log::warning('inbound: identity check failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
            }
        } else {
            $identityVerified = $domain->isVerified();
        }

        $mx = $this->dns->mx($domain->domain);
        $ours = in_array(Domain::inboundMxHost(), $mx, true);
        $foreign = array_values(array_diff($mx, [Domain::inboundMxHost()]));

        $domain->update([
            'inbound_identity_verified' => $identityVerified,
            'inbound_dkim_tokens' => $tokens ?? $domain->inbound_dkim_tokens,
            'inbound_status' => $ours && $identityVerified ? 'verified' : 'pending',
            'inbound_foreign_mx' => $foreign ?: null,
            'inbound_checked_at' => now(),
        ]);

        return $domain->fresh();
    }

    /**
     * The per-domain settings a customer edits: accept mode, accepted
     * addresses, and which of the ACCOUNT's endpoints receive this domain's
     * email.received events (null = all of them).
     *
     * @param  array<string, mixed>  $input
     */
    public function updateSettings(Domain $domain, User $account, array $input): Domain
    {
        $data = validator($input, [
            'mode' => ['sometimes', Rule::in(['catch_all', 'addresses'])],
            'addresses' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_ADDRESSES],
            // A local part, optionally with the domain, optionally with * wildcards.
            'addresses.*' => ['string', 'max:64', 'regex:/^[a-z0-9._%+*\-]+(@[a-z0-9.\-]+)?$/i'],
            'endpoint_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'endpoint_ids.*' => ['integer'],
        ])->validate();

        $changes = [];

        if (array_key_exists('mode', $data)) {
            $changes['inbound_mode'] = $data['mode'];
        }

        if (array_key_exists('addresses', $data)) {
            $addresses = collect($data['addresses'] ?? [])
                ->map(fn (string $a) => strtolower(trim($a)))
                ->each(function (string $a, int $i) use ($domain) {
                    if (str_contains($a, '@') && substr($a, strpos($a, '@') + 1) !== $domain->domain) {
                        throw ValidationException::withMessages(["addresses.{$i}" => "Addresses must be on {$domain->domain}."]);
                    }
                })
                ->map(fn (string $a) => str_contains($a, '@') ? strstr($a, '@', true) : $a)
                ->filter()
                ->unique()
                ->values()
                ->all();
            $changes['inbound_addresses'] = $addresses ?: null;
        }

        if (array_key_exists('endpoint_ids', $data)) {
            $ids = $data['endpoint_ids'];

            if ($ids !== null) {
                $ids = array_values(array_unique(array_map('intval', $ids)));
                $owned = $account->webhookEndpoints()->whereIn('id', $ids)->pluck('id')->all();

                if (count($owned) !== count($ids)) {
                    throw ValidationException::withMessages(['endpoint_ids' => 'One or more webhook endpoints do not exist.']);
                }
            }

            $changes['inbound_endpoint_ids'] = $ids;
        }

        $mode = $changes['inbound_mode'] ?? $domain->inbound_mode;
        $list = array_key_exists('inbound_addresses', $changes) ? $changes['inbound_addresses'] : $domain->inbound_addresses;

        if ($mode === 'addresses' && empty($list)) {
            throw ValidationException::withMessages(['addresses' => 'Add at least one address, or accept every address.']);
        }

        $domain->update($changes);

        return $domain->fresh();
    }

    /**
     * What the domain page shows: the settings plus the last 7 and 30 days
     * of received / dropped counts.
     *
     * @return array<string, mixed>
     */
    public function present(Domain $domain): array
    {
        return [
            'enabled' => (bool) $domain->inbound_enabled,
            'status' => $domain->inbound_enabled ? ($domain->inbound_status ?? 'pending') : 'off',
            'region' => Domain::inboundRegion(),
            'mx_host' => Domain::inboundMxHost(),
            'identity_verified' => (bool) $domain->inbound_identity_verified,
            'foreign_mx' => array_values($domain->inbound_foreign_mx ?? []),
            'mode' => $domain->inbound_mode ?? 'catch_all',
            'addresses' => array_values($domain->inbound_addresses ?? []),
            'endpoint_ids' => $domain->inbound_endpoint_ids === null ? null : array_values($domain->inbound_endpoint_ids),
            'checked_at' => $domain->inbound_checked_at,
            'records' => $domain->inboundDnsRecords(),
        ];
    }

    /** @return array<string, array<string, int>> */
    public function stats(Domain $domain): array
    {
        $out = [];

        foreach ([7, 30] as $days) {
            $rows = InboundEmail::where('domain_id', $domain->id)
                ->where('received_at', '>=', now()->subDays($days))
                ->selectRaw('status, drop_reason, spam_verdict, count(*) as n')
                ->groupBy('status', 'drop_reason', 'spam_verdict')
                ->get();

            $out["last_{$days}_days"] = [
                'received' => (int) $rows->where('status', 'received')->sum('n'),
                'dropped' => (int) $rows->where('status', 'dropped')->sum('n'),
                'spam' => (int) $rows->where('status', 'received')->where('spam_verdict', 'FAIL')->sum('n'),
                'address_not_accepted' => (int) $rows->where('drop_reason', 'address_not_accepted')->sum('n'),
                'quota_exceeded' => (int) $rows->where('drop_reason', 'quota_exceeded')->sum('n'),
                'virus' => (int) $rows->where('drop_reason', 'virus')->sum('n'),
            ];
        }

        return $out;
    }

    /**
     * Delete the inbound-region identity when receiving needed one and no
     * other row still uses that name in that region (a domain that SENDS
     * from the inbound region, or another row receiving for it). Best
     * effort - turning receiving off must never fail on AWS.
     */
    public function teardownIdentity(Domain $domain): void
    {
        if (! $domain->inbound_enabled || ! $domain->needsInboundIdentity()) {
            return;
        }

        $stillUsed = Domain::where('domain', $domain->domain)
            ->where('id', '!=', $domain->id)
            ->where(fn ($q) => $q->where('region', Domain::inboundRegion())->orWhere('inbound_enabled', true))
            ->exists();

        if ($stillUsed) {
            return;
        }

        try {
            $this->inboundSes()->deleteEmailIdentity($domain->domain);
        } catch (\Throwable $e) {
            Log::warning('inbound: identity teardown failed', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
        }
    }
}
