<?php

namespace App\Mail\Transport;

use App\Models\TransportIdentity;
use App\Services\DnsLookup;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\RawMessage;

/**
 * The "smtp" MailTransport driver: customer email goes out through any SMTP
 * relay (a local Postfix, or a provider's SMTP endpoint), DKIM-signed with
 * the sending domain's own key.
 *
 * Domain verification is the DKIM TXT record itself: a domain verifies once
 * {selector}._domainkey.{domain} publishes the key Sendscape generated, which
 * proves DNS control and makes the signature checkable at the same time.
 *
 * No provider-side extras: no tenants, configuration sets, tracking domains,
 * receiving or delivery events. A message the relay accepts stays "sent".
 */
class SmtpTransport implements MailTransport
{
    /** @var array<string, mixed> */
    protected array $config;

    protected ?string $region = null;

    /**
     * @param  array<string, mixed>|null  $config  Defaults to config('mail_transport.smtp').
     */
    public function __construct(
        protected DnsLookup $dns,
        ?array $config = null,
        protected ?TransportInterface $transport = null,
    ) {
        $this->config = $config ?? (array) config('mail_transport.smtp');
    }

    public function name(): string
    {
        return 'smtp';
    }

    public function supports(string $capability): bool
    {
        return false;
    }

    public function region(): string
    {
        return $this->region ?? (string) config('services.ses.region', 'default');
    }

    /** Regions mean nothing to a relay; the label is kept for the caller. */
    public function forRegion(?string $region): static
    {
        if ($region === null || $region === $this->region()) {
            return $this;
        }

        $clone = clone $this;
        $clone->region = $region;

        return $clone;
    }

    public function createDomainIdentity(string $domain): array
    {
        $domain = strtolower($domain);
        $identity = TransportIdentity::where('driver', 'smtp')->where('domain', $domain)->first();

        if (! $identity) {
            [$private, $public] = DkimSigner::generateKeyPair((int) ($this->config['dkim_bits'] ?? 2048));
            $identity = TransportIdentity::create([
                'driver' => 'smtp',
                'domain' => $domain,
                'dkim_selector' => (string) ($this->config['dkim_selector'] ?? 'sendscape'),
                'dkim_public_key' => $public,
                'dkim_private_key' => $private,
            ]);
        }

        return ['tokens' => [], 'status' => $identity->dkim_verified_at ? 'SUCCESS' : 'PENDING'];
    }

    public function getIdentity(string $domain): array
    {
        $identity = self::identity($domain) ?? throw IdentityNotFound::for($domain);

        $published = $this->publishesKey($identity);

        if ($published && ! $identity->dkim_verified_at) {
            $identity->forceFill(['dkim_verified_at' => now()])->save();
        } elseif (! $published && $identity->dkim_verified_at) {
            // The record was removed: stop trusting the domain until it is back.
            $identity->forceFill(['dkim_verified_at' => null])->save();
        }

        return [
            'verified' => $published,
            'dkim_status' => $published ? 'SUCCESS' : 'PENDING',
            'tokens' => [],
            'mail_from_domain' => null,
            'mail_from_status' => null,
        ];
    }

    public function deleteEmailIdentity(string $domain): void
    {
        TransportIdentity::where('driver', 'smtp')->where('domain', strtolower($domain))->delete();
    }

    /** The relay owns the Return-Path; nothing to configure per domain. */
    public function setMailFromDomain(string $domain, string $mailFromDomain): void {}

    public function sendRaw(string $rawMessage, array $recipients, ?string $tenantName = null, array $options = []): string
    {
        $message = DkimSigner::toCrlf($rawMessage);
        [$head] = DkimSigner::split($message);

        $from = self::headerAddress($head, 'from');
        $messageId = self::headerMessageId($head);

        if ($messageId === null) {
            $messageId = self::newMessageId($from);
            $message = 'Message-ID: <'.$messageId.">\r\n".$message;
        }

        $this->deliver($message, $from, $recipients);

        return $messageId;
    }

    public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
    {
        $fromAddress = Address::create($from);
        $messageId = self::newMessageId($fromAddress->getAddress());

        $email = (new Email)
            ->from($fromAddress)
            ->to(...array_map(Address::create(...), array_values($to)))
            ->subject($subject);

        if (! empty($options['cc'])) {
            $email->cc(...array_map(Address::create(...), array_values($options['cc'])));
        }

        $replyTos = array_values(array_unique(array_filter(array_merge(
            $replyTo ? [$replyTo] : [],
            $options['reply_to'] ?? [],
        ))));
        if ($replyTos) {
            $email->replyTo(...array_map(Address::create(...), $replyTos));
        }

        if ($html !== null) {
            $email->html($html);
        }
        if ($text !== null) {
            $email->text($text);
        }

        // System headers first; a customer header never overrides one, the
        // same rule SesClient applies.
        $set = [];
        foreach ([(array) $headers, (array) ($options['headers'] ?? [])] as $group) {
            foreach ($group as $name => $value) {
                $key = strtolower((string) $name);
                if (isset($set[$key]) || in_array($key, ['from', 'to', 'cc', 'bcc', 'subject', 'reply-to', 'message-id', 'date', 'mime-version', 'content-type'], true)) {
                    continue;
                }
                $set[$key] = true;
                $email->getHeaders()->addTextHeader((string) $name, (string) $value);
            }
        }

        foreach ($options['attachments'] ?? [] as $a) {
            $part = new DataPart($a['content'], $a['filename'], $a['content_type'] ?? null);
            $inline = ($a['disposition'] ?? (isset($a['content_id']) ? 'inline' : 'attachment')) === 'inline';
            if ($inline) {
                $part->asInline();
            }
            if (! empty($a['content_id'])) {
                $part->setContentId($a['content_id']);
            }
            $email->addPart($part);
        }

        $email->getHeaders()->addIdHeader('Message-ID', $messageId);

        // Bcc never goes into the rendered headers: those recipients are on
        // the envelope only.
        $recipients = array_merge(array_values($to), array_values($options['cc'] ?? []), array_values($options['bcc'] ?? []));

        $this->deliver($email->toString(), $fromAddress->getAddress(), $recipients);

        return $messageId;
    }

    /** Our suppression table is the only list; nothing to mirror. */
    public function suppress(string $address, string $reason, ?string $tenantName = null): bool
    {
        return false;
    }

    public function unsuppress(string $address, ?string $tenantName = null): bool
    {
        return true;
    }

    /** The stored identity for $domain, null when none was created. */
    public static function identity(string $domain): ?TransportIdentity
    {
        return TransportIdentity::where('driver', 'smtp')->where('domain', strtolower($domain))->first();
    }

    /**
     * Sign (when enabled and the sender's domain has a key) and hand the
     * message to the relay.
     *
     * @param  array<int, string>  $recipients
     */
    protected function deliver(string $message, string $from, array $recipients): void
    {
        if (! empty($this->config['dkim_sign'])) {
            $identity = self::identity(Str::after($from, '@'));
            if ($identity) {
                $message = (new DkimSigner($identity->domain, $identity->dkim_selector, $identity->dkim_private_key))->sign($message);
            }
        }

        $sender = (string) ($this->config['return_path'] ?? '') ?: $from;

        $this->transport()->send(new RawMessage($message), new Envelope(
            new Address($sender),
            array_map(fn (string $r) => new Address(Address::create($r)->getAddress()), array_values(array_unique($recipients))),
        ));
    }

    protected function transport(): TransportInterface
    {
        if ($this->transport) {
            return $this->transport;
        }

        $encryption = strtolower((string) ($this->config['encryption'] ?? 'tls'));
        $transport = new EsmtpTransport(
            (string) ($this->config['host'] ?? '127.0.0.1'),
            (int) ($this->config['port'] ?? 587),
            $encryption === 'ssl',
        );

        if ($encryption === 'none') {
            $transport->setAutoTls(false);
        }
        if (! empty($this->config['username'])) {
            $transport->setUsername((string) $this->config['username']);
            $transport->setPassword((string) ($this->config['password'] ?? ''));
        }
        $transport->getStream()->setTimeout((float) ($this->config['timeout'] ?? 30));

        return $this->transport = $transport;
    }

    /** Whether the domain's DKIM TXT record carries this identity's key. */
    protected function publishesKey(TransportIdentity $identity): bool
    {
        foreach ($this->dns->txt($identity->dkimHost()) as $record) {
            $compact = preg_replace('/\s+/', '', $record);
            if (preg_match('/(?:^|;)p=([^;]+)/', $compact, $m) && $m[1] === $identity->dkim_public_key) {
                return true;
            }
        }

        return false;
    }

    protected static function newMessageId(string $from): string
    {
        $domain = Str::after($from, '@') ?: 'localhost';

        return Str::uuid()->toString().'@'.$domain;
    }

    /** The bare address of the first mailbox in a header, '' when absent. */
    protected static function headerAddress(string $head, string $name): string
    {
        foreach (DkimSigner::headerFields($head) as $field) {
            [$fieldName, $value] = array_pad(explode(':', $field, 2), 2, '');
            if (strtolower(trim($fieldName)) !== $name) {
                continue;
            }
            $value = trim(str_replace("\r\n", '', $value));
            if (preg_match('/<([^>]+)>/', $value, $m)) {
                return trim($m[1]);
            }

            return trim(explode(',', $value)[0]);
        }

        return '';
    }

    protected static function headerMessageId(string $head): ?string
    {
        foreach (DkimSigner::headerFields($head) as $field) {
            if (preg_match('/^message-id:\s*<?([^>\s]+)>?/i', str_replace("\r\n", '', $field), $m)) {
                return $m[1];
            }
        }

        return null;
    }
}
