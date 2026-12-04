<?php

namespace App\Mail\Transport;

/**
 * The provider every customer email leaves through. Sendscape Cloud runs on
 * the SES driver (App\Services\SesClient); a self-hosted install can pick the
 * generic SMTP driver instead (SmtpTransport) - see config/mail_transport.php.
 *
 * The contract is deliberately the subset SendCore, DomainManager and the
 * suppression rail need. Provider-only machinery (SES tenants, configuration
 * sets, receipt rules, notification topics) stays on the driver itself and
 * is reached only after supports() says the driver has it.
 *
 * Signatures match SesClient's exactly, so every existing SesClient (and the
 * test fakes extending it) already satisfies this interface.
 */
interface MailTransport
{
    /** Short driver id: "ses" or "smtp". */
    public function name(): string;

    /** Whether this driver offers a Capability::* feature. */
    public function supports(string $capability): bool;

    /** The region every call on this instance goes to (SMTP: a label only). */
    public function region(): string;

    /** This transport pointed at $region. */
    public function forRegion(?string $region): static;

    /**
     * Start (or reuse) the sending identity for $domain.
     *
     * @return array{tokens: array<int, string>, status: string}
     */
    public function createDomainIdentity(string $domain): array;

    /**
     * Current verification state of $domain's identity. Throws
     * IdentityNotFound (SMTP) or an AWS NotFoundException (SES) when absent.
     *
     * @return array{verified: bool, dkim_status: string, tokens: array<int, string>, mail_from_domain: ?string, mail_from_status: ?string}
     */
    public function getIdentity(string $domain): array;

    public function deleteEmailIdentity(string $domain): void;

    public function setMailFromDomain(string $domain, string $mailFromDomain): void;

    /**
     * @param  array<int, string>  $recipients
     * @param  array<string, mixed>  $options
     * @return string The provider message id.
     */
    public function sendRaw(string $rawMessage, array $recipients, ?string $tenantName = null, array $options = []): string;

    /**
     * @param  array<int, string>  $to
     * @param  array<string, string>|null  $headers
     * @param  array<string, mixed>  $options  See SesClient::sendEmail().
     * @return string The provider message id.
     */
    public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string;

    /** Mirror a suppression onto the provider's own list, when it has one. */
    public function suppress(string $address, string $reason, ?string $tenantName = null): bool;

    public function unsuppress(string $address, ?string $tenantName = null): bool;
}
