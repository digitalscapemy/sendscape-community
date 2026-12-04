<?php

namespace App\Exceptions;

use App\Support\Brand;
use Illuminate\Http\JsonResponse;

/**
 * A domain add/verify refused by a business rule (duplicate, plan cap,
 * claimed by another account). Thrown by DomainManager and rendered straight
 * to the `{error, message}` envelope, so the customer and superadmin
 * controllers answer identically without each catching it.
 */
class DomainRefused extends \RuntimeException
{
    public function __construct(public readonly string $error, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function duplicate(): self
    {
        return new self('duplicate', 'Domain already added.');
    }

    public static function limitReached(int $limit): self
    {
        return new self(
            'domain_limit_reached',
            "Your plan allows {$limit} sending domain".($limit === 1 ? '' : 's').'. Upgrade to add more.',
        );
    }

    public static function claimed(): self
    {
        return new self('domain_claimed', 'This domain is already verified by another account.', 409);
    }

    public static function paused(): self
    {
        return new self('account_paused', 'Sending is paused on this account, so new domains cannot be added. Check Account health for the reason and how to appeal.', 403);
    }

    public static function blocked(): self
    {
        return new self('domain_blocked', 'This domain cannot be used for sending. Contact '.Brand::supportEmail().'.');
    }

    public static function brandImpersonation(string $brand): self
    {
        return new self('domain_brand_impersonation', "This domain imitates {$brand} and cannot be used for sending. Contact ".Brand::supportEmail()." if you are an authorised partner.");
    }

    public static function invalidDomain(): self
    {
        return new self('invalid_domain', 'Enter a domain you own, such as example.com or example.com.my.');
    }

    /** $rootPending: the account has $root but has not verified it yet. */
    public static function subdomain(string $domain, string $root, bool $rootPending): self
    {
        return new self('subdomain_not_allowed', $rootPending
            ? "Verify {$root} first, then you can add {$domain}."
            : "Add and verify {$root} first. After that you can add {$domain}, or send from it straight away.");
    }

    public static function regionUnavailable(string $region): self
    {
        return new self('region_unavailable', "The {$region} region is not available for new domains yet.");
    }

    public static function inboundNeedsVerifiedDomain(): self
    {
        return new self('domain_not_verified', 'Verify the domain before turning on receiving.');
    }

    public static function inboundUnavailable(): self
    {
        return new self('inbound_unavailable', 'Receiving is not available on the mail transport this installation uses.');
    }

    public static function inboundClaimed(): self
    {
        return new self('inbound_claimed', 'Another account is already receiving email for this domain.', 409);
    }

    public static function sameOwner(): self
    {
        return new self('same_owner', 'The domain already belongs to this account.');
    }

    public static function broadcastInFlight(): self
    {
        return new self(
            'broadcast_in_flight',
            'A broadcast is sending or scheduled from this domain. Cancel or let it finish before transferring.',
            409,
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->error, 'message' => $this->getMessage()], $this->status);
    }
}
