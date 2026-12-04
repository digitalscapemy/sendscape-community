<?php

namespace App\Mail\Transport;

/**
 * DKIM (RFC 6376) signer for a finished RFC 5322 message: rsa-sha256,
 * relaxed/relaxed canonicalization. Works on the raw text, so it signs both
 * what the SMTP relay daemon hands over verbatim and what SmtpTransport
 * renders from parts - one code path for both.
 */
class DkimSigner
{
    /**
     * Headers signed when present. Signing an absent header would make any
     * later addition break the signature, so only present ones go in h=.
     */
    public const SIGNED_HEADERS = [
        'from', 'to', 'cc', 'reply-to', 'subject', 'date', 'message-id',
        'mime-version', 'content-type', 'content-transfer-encoding',
        'list-unsubscribe', 'list-unsubscribe-post', 'in-reply-to', 'references',
    ];

    public function __construct(
        protected string $domain,
        protected string $selector,
        protected string $privateKeyPem,
    ) {}

    /** $message with a DKIM-Signature header prepended. */
    public function sign(string $message, ?int $timestamp = null): string
    {
        $message = self::toCrlf($message);
        [$head, $body] = self::split($message);

        $bodyHash = base64_encode(hash('sha256', self::canonicalBody($body), true));

        $fields = self::headerFields($head);
        $signed = [];
        $data = '';
        // Each name once, its LAST occurrence: what a verifier picks first
        // when it walks h= from the bottom of the header block.
        foreach (self::SIGNED_HEADERS as $name) {
            $field = self::lastField($fields, $name);
            if ($field === null) {
                continue;
            }
            $signed[] = $name;
            $data .= self::canonicalHeader($field)."\r\n";
        }

        $tags = 'v=1; a=rsa-sha256; c=relaxed/relaxed; d='.$this->domain
            .'; s='.$this->selector
            .'; t='.($timestamp ?? time())
            .'; h='.implode(':', $signed)
            .'; bh='.$bodyHash
            .'; b=';

        $data .= self::canonicalHeader('DKIM-Signature: '.$tags);

        $key = openssl_pkey_get_private($this->privateKeyPem);
        if ($key === false || ! openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('DKIM signing failed: the private key is unusable.');
        }

        return 'DKIM-Signature: '.$tags.base64_encode($signature)."\r\n".$message;
    }

    /**
     * A fresh RSA key pair: [PEM private key, base64 DER public key - the
     * p= value of the DNS record].
     *
     * @return array{0: string, 1: string}
     */
    public static function generateKeyPair(int $bits = 2048): array
    {
        $args = ['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key = openssl_pkey_new($args);

        // Windows PHP does not find its bundled openssl.cnf on its own (same
        // workaround as domain-connect:keys; forward slashes required).
        if ($key === false) {
            $cnf = str_replace('\\', '/', dirname(PHP_BINARY)).'/extras/ssl/openssl.cnf';
            if (is_file($cnf)) {
                $args['config'] = $cnf;
                $key = openssl_pkey_new($args);
            }
        }

        if ($key === false || ! openssl_pkey_export($key, $private, null, $args)) {
            throw new \RuntimeException('Could not generate a DKIM key pair (is the openssl extension configured?).');
        }
        $public = openssl_pkey_get_details($key)['key'];

        return [$private, self::pemBody($public)];
    }

    /** The base64 inside a PEM block, without armour or line breaks. */
    public static function pemBody(string $pem): string
    {
        return preg_replace('/-----[^-]+-----|\s+/', '', $pem);
    }

    public static function toCrlf(string $text): string
    {
        return preg_replace("/\r\n|\r|\n/", "\r\n", $text);
    }

    /**
     * @return array{0: string, 1: string} header block (no trailing blank line), body
     */
    public static function split(string $message): array
    {
        $at = strpos($message, "\r\n\r\n");
        if ($at === false) {
            return [rtrim($message, "\r\n"), ''];
        }

        return [substr($message, 0, $at), substr($message, $at + 4)];
    }

    /**
     * Header fields in order, each with its folded continuation lines.
     *
     * @return list<string>
     */
    public static function headerFields(string $head): array
    {
        $fields = [];
        foreach (explode("\r\n", $head) as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t") && $fields) {
                $fields[count($fields) - 1] .= "\r\n".$line;
            } elseif ($line !== '') {
                $fields[] = $line;
            }
        }

        return $fields;
    }

    /** @param list<string> $fields */
    protected static function lastField(array $fields, string $name): ?string
    {
        for ($i = count($fields) - 1; $i >= 0; $i--) {
            $colon = strpos($fields[$i], ':');
            if ($colon !== false && strtolower(trim(substr($fields[$i], 0, $colon))) === $name) {
                return $fields[$i];
            }
        }

        return null;
    }

    /** RFC 6376 3.4.2 relaxed header canonicalization (no trailing CRLF). */
    public static function canonicalHeader(string $field): string
    {
        $colon = strpos($field, ':');
        $name = strtolower(rtrim(substr($field, 0, $colon)));
        $value = str_replace("\r\n", '', substr($field, $colon + 1));
        $value = trim(preg_replace('/[ \t]+/', ' ', $value), " \t");

        return $name.':'.$value;
    }

    /** RFC 6376 3.4.4 relaxed body canonicalization. */
    public static function canonicalBody(string $body): string
    {
        $lines = explode("\r\n", $body);
        foreach ($lines as $i => $line) {
            $lines[$i] = rtrim(preg_replace('/[ \t]+/', ' ', $line), " \t");
        }
        while ($lines && end($lines) === '') {
            array_pop($lines);
        }

        return $lines ? implode("\r\n", $lines)."\r\n" : '';
    }
}
