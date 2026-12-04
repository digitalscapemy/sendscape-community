<?php

namespace App\Mcp;

use App\Models\ApiKey;
use App\Models\McpConnection;
use App\Models\Membership;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who an MCP call acts for, resolved once per request by ResolveMcpAccount.
 *
 * Same split as the dashboard: $actor is the HUMAN (or the key's owner), and
 * $account is the User row that OWNS the data - the tenant key every service
 * takes. What a tool may do comes from one of two places:
 *   - OAuth: the person's role on that account (App\Support\Roles), so an
 *     assistant can never do more than its human could in the dashboard.
 *   - ss_ API key: full_access acts as the owner minus billing/keys/team
 *     (a key must not be able to mint keys or move money); sending_access
 *     may only send, exactly as on /v1.
 */
final class McpContext
{
    public const ATTRIBUTE = 'mcp_context';

    /**
     * All a DOMAIN-BOUND key may do over MCP. The binding confines a key to
     * one sending domain, but broadcasts, automations, domains, webhooks and
     * contacts are account-wide - a bound key reaching them could send from
     * (or read mail of) the account's other domains. Received mail is scoped
     * to the bound domain by the tools themselves, as on /v1.
     */
    private const DOMAIN_BOUND_ALLOWED = ['emails.send', 'emails.read', 'inbound.read'];

    /** API keys never reach these, whatever their permission. */
    private const KEY_EXCLUDED = ['billing.manage', 'keys.read', 'keys.write', 'team.manage', 'account.manage'];

    public function __construct(
        public readonly User $actor,
        public readonly User $account,
        public readonly string $role,
        public readonly ?ApiKey $apiKey = null,
        public readonly ?McpConnection $connection = null,
    ) {}

    /**
     * The context of the current request. Outside HTTP (the laravel/mcp test
     * harness's actingAs) no middleware ran, so the authenticated person acts
     * on their own account as its owner - the same fallback Request::account()
     * uses for /v1.
     */
    public static function current(): self
    {
        $context = request()->attributes->get(self::ATTRIBUTE);

        if ($context instanceof self) {
            return $context;
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            throw new AuthorizationException('this connection is not signed in to a Sendscape account.');
        }

        return new self($user, $user, Membership::ownerFor($user)->role);
    }

    /**
     * Two MCP-only abilities sit beside the Roles map: emails.read and
     * emails.send. Sending follows broadcasts.write (the dashboard's only
     * other send path), so a viewer can read but never send.
     */
    public function allows(string $ability): bool
    {
        if ($this->apiKey) {
            if (! $this->apiKey->hasFullAccess()) {
                return $ability === 'emails.send';
            }

            if ($this->apiKey->domain_id && ! in_array($ability, self::DOMAIN_BOUND_ALLOWED, true)) {
                return false;
            }

            return ! in_array($ability, self::KEY_EXCLUDED, true)
                && ($ability === 'emails.send' || $ability === 'emails.read' || Roles::allows(Roles::OWNER, $ability));
        }

        return match ($ability) {
            'emails.read' => Roles::allows($this->role, 'account.read'),
            'emails.send' => Roles::allows($this->role, 'broadcasts.write'),
            default => Roles::allows($this->role, $ability),
        };
    }

    /** The domain a bound API key is confined to, null for everyone else. */
    public function boundDomainId(): ?int
    {
        return $this->apiKey?->domain_id;
    }

    public function authorize(string $ability): void
    {
        if (! $this->allows($ability)) {
            throw new AuthorizationException(match (true) {
                $this->apiKey?->domain_id !== null && $this->apiKey->hasFullAccess() => 'this API key is bound to one domain and may only send and read email for it. Use an unbound full-access key, or connect over OAuth.',
                $this->apiKey !== null => 'this API key is not allowed to do that. Use a full-access key, or connect over OAuth.',
                default => "your role ({$this->role}) on this account does not allow that.",
            });
        }
    }
}
