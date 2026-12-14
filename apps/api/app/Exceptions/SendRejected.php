<?php

namespace App\Exceptions;

use App\Support\Brand;
use Exception;

/**
 * Thrown when SendCore refuses a message (paused user, unverified domain,
 * suppressed recipient, quota exceeded). Carries an HTTP status + machine code
 * so both the HTTP API and the SMTP daemon can translate it cleanly.
 */
class SendRejected extends Exception
{
    public function __construct(
        public string $reason,       // machine code, e.g. quota_exceeded
        string $message,
        public int $status = 422,
        // Which quota ran out - 'daily' or 'monthly'. Set only by
        // quotaExceeded(), so the alert layer never has to parse a message.
        public ?string $period = null,
    ) {
        parent::__construct($message);
    }

    public static function paused(): self
    {
        return new self('account_paused', 'This account is paused and cannot send mail.', 403);
    }

    public static function sendingUnavailable(): self
    {
        return new self('sending_unavailable', 'Sending from this region is temporarily unavailable. Your quota was refunded - it is safe to retry later.', 503);
    }

    public static function brandImpersonation(string $detail): self
    {
        return new self('brand_impersonation', "{$detail} Sending is paused while we review this account. Contact ".Brand::supportEmail().' if this is a mistake.', 403);
    }

    /**
     * A protected brand on the sender or a lookalike link, with no
     * authorization covering it. The account is NOT paused: only this
     * message is refused, and the customer can apply for brand verification.
     */
    public static function brandVerificationRequired(string $detail, string $brand): self
    {
        return new self('brand_verification_required', "{$detail} Using {$brand} on this domain needs brand verification. Apply under Domains > Brand verification; other mail keeps sending.", 403);
    }

    public static function contentBlocked(string $detail): self
    {
        return new self('content_blocked', "This message looks like phishing ({$detail}). Sending is paused while we review this account. Contact ".Brand::supportEmail().' if this is a mistake.', 403);
    }

    public static function domainNotVerified(string $domain): self
    {
        return new self('domain_not_verified', "The sending domain '{$domain}' is not verified for this account.", 422);
    }

    public static function suppressed(string $address): self
    {
        return new self('recipient_suppressed', "The recipient '{$address}' is on your suppression list.", 422);
    }

    public static function quotaExceeded(string $period): self
    {
        return new self('quota_exceeded', "Your {$period} sending quota has been reached.", 429, $period);
    }

    /** Pay-as-you-go reached its cap: a monthly refusal, with its own words. */
    public static function overageCapReached(): self
    {
        return new self('quota_exceeded', 'Your monthly sending quota and its pay-as-you-go cap have been reached. Raise the cap on the Billing page or wait for the next period.', 429, 'monthly');
    }

    /** The customer's own monthly cap (Mailgun's custom sending limit). */
    public static function customLimitReached(int $limit): self
    {
        return new self('custom_limit_reached', "Your custom sending limit of {$limit} emails this period has been reached. Re-enable sending or raise the limit.", 429);
    }

    /** One sending domain disabled on its own bounce/complaint rate (Mailgun's model). */
    public static function domainDisabled(string $domain): self
    {
        return new self('domain_disabled', "Sending from '{$domain}' is disabled because its bounce or complaint rate went over the limit. Contact ".Brand::supportEmail().' to re-enable it.', 403);
    }

    public static function tooManyRecipients(int $max): self
    {
        return new self('too_many_recipients', "A single message may not exceed {$max} recipients.", 422);
    }

    public static function invalidBatch(int $max): self
    {
        return new self('invalid_batch', "The body must be a JSON array of 1 to {$max} messages.", 422);
    }

    public static function keyDomainMismatch(string $domain): self
    {
        return new self('key_domain_mismatch', "This API key may only send from {$domain}.", 403);
    }

    public static function invalidCursor(): self
    {
        return new self('invalid_cursor', 'The cursor is not one this API issued. Start again without it.', 422);
    }

    public static function missingBody(): self
    {
        return new self('missing_body', 'Provide at least one of "html" or "text".', 422);
    }

    public static function attachmentTypeNotAllowed(string $filename): self
    {
        return new self('attachment_type_not_allowed', "Attachment '{$filename}': executable and script files are not accepted.", 422);
    }

    public static function invalidHeader(string $name, string $why = 'is reserved or malformed'): self
    {
        return new self('invalid_header', "The header '{$name}' {$why}.", 422);
    }

    public static function tooManyHeaders(int $max): self
    {
        return new self('invalid_header', "A single message may not carry more than {$max} custom headers.", 422);
    }

    public static function invalidTag(string $name): self
    {
        return new self('invalid_tag', "The tag '{$name}' is malformed: names and values use letters, digits, - and _ (max 256).", 422);
    }

    public static function invalidAttachment(string $filename, string $why): self
    {
        return new self('invalid_attachment', "Attachment '{$filename}': {$why}.", 422);
    }

    public static function attachmentFetchFailed(string $filename, string $why): self
    {
        return new self('attachment_fetch_failed', "Attachment '{$filename}': could not fetch path - {$why}", 422);
    }

    public static function attachmentFetchRateLimited(): self
    {
        return new self('rate_limited', 'Too many attachment downloads - slow down and retry in a minute.', 429);
    }

    public static function tooManyAttachments(int $max): self
    {
        return new self('invalid_attachment', "A single message may not carry more than {$max} attachments.", 422);
    }

    public static function attachmentsTooLarge(int $maxBytes): self
    {
        $mb = (int) round($maxBytes / 1024 / 1024);

        return new self('attachments_too_large', "Attachments may not exceed {$mb} MB in total (decoded).", 422);
    }

    public static function sandboxMixedRecipients(): self
    {
        return new self('sandbox_mixed_recipients', 'Sandbox addresses cannot be mixed with real recipients in one message.', 422);
    }

    public static function sandboxUnknownAddress(string $address): self
    {
        return new self('invalid_sandbox_address', "'{$address}' is not a sandbox address. Use delivered@, bounced@, complained@ or suppressed@".Brand::sandboxDomain().'.', 422);
    }
}
