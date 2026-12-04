<?php

namespace Tests\Unit;

use App\Mail\Transport\DkimSigner;
use PHPUnit\Framework\TestCase;

class DkimSignerTest extends TestCase
{
    /** @var array{0: string, 1: string} */
    protected static array $keys;

    public static function setUpBeforeClass(): void
    {
        self::$keys = DkimSigner::generateKeyPair(1024);
    }

    protected function message(string $body = "Hello  there \r\n\r\n\r\n"): string
    {
        return "From: Ann <ann@example.com>\r\n"
            ."To: bob@dest.test\r\n"
            ."Subject:  A   folded\r\n subject\r\n"
            ."Date: Thu, 03 Dec 2026 10:00:00 +0000\r\n"
            ."Message-ID: <abc@example.com>\r\n"
            ."X-Not-Signed: yes\r\n"
            ."\r\n".$body;
    }

    /**
     * An independent verifier: rebuild the signed data from the signed
     * message the way a receiving server does and check it with the PUBLIC key.
     */
    protected function verifies(string $signed): bool
    {
        [$head, $body] = DkimSigner::split($signed);
        $fields = DkimSigner::headerFields($head);
        $sigField = array_shift($fields);
        $this->assertStringStartsWith('DKIM-Signature:', $sigField);

        preg_match_all('/(\w+)=([^;]*)/', substr($sigField, strlen('DKIM-Signature:')), $m, PREG_SET_ORDER);
        $tags = [];
        foreach ($m as [, $k, $v]) {
            $tags[$k] = trim($v);
        }

        if (base64_encode(hash('sha256', DkimSigner::canonicalBody($body), true)) !== $tags['bh']) {
            return false;
        }

        $data = '';
        foreach (explode(':', $tags['h']) as $name) {
            foreach (array_reverse($fields) as $field) {
                if (strtolower(trim(strstr($field, ':', true))) === $name) {
                    $data .= DkimSigner::canonicalHeader($field)."\r\n";
                    break;
                }
            }
        }
        $data .= DkimSigner::canonicalHeader(preg_replace('/b=[^;]*$/', 'b=', $sigField));

        $public = "-----BEGIN PUBLIC KEY-----\n".chunk_split(self::$keys[1], 64, "\n")."-----END PUBLIC KEY-----\n";

        return openssl_verify($data, base64_decode($tags['b']), $public, OPENSSL_ALGO_SHA256) === 1;
    }

    public function test_signature_verifies_with_the_public_key(): void
    {
        $signed = (new DkimSigner('example.com', 'sendscape', self::$keys[0]))->sign($this->message(), 1_800_000_000);

        $this->assertStringContainsString('d=example.com; s=sendscape; t=1800000000;', $signed);
        $this->assertStringContainsString('h=from:to:subject:date:message-id;', $signed);
        $this->assertTrue($this->verifies($signed));
    }

    public function test_relaxed_canonicalization_survives_whitespace_changes(): void
    {
        $signed = (new DkimSigner('example.com', 'sendscape', self::$keys[0]))->sign($this->message());

        // What relays commonly do: trailing whitespace and blank lines at the end.
        $mangled = str_replace("Hello  there \r\n", "Hello there\r\n", $signed)."\r\n\r\n";

        $this->assertTrue($this->verifies($mangled));
    }

    public function test_a_changed_body_fails_verification(): void
    {
        $signed = (new DkimSigner('example.com', 'sendscape', self::$keys[0]))->sign($this->message());

        $this->assertFalse($this->verifies(str_replace('Hello', 'Goodbye', $signed)));
    }

    public function test_bare_lf_messages_are_normalised_to_crlf(): void
    {
        $lf = str_replace("\r\n", "\n", $this->message());

        $signed = (new DkimSigner('example.com', 'sendscape', self::$keys[0]))->sign($lf);

        $this->assertSame(0, preg_match('/(?<!\r)\n/', $signed), 'no bare LF may remain');
        $this->assertTrue($this->verifies($signed));
    }

    public function test_canonical_body_of_an_empty_body_is_empty(): void
    {
        $this->assertSame('', DkimSigner::canonicalBody(''));
        $this->assertSame('', DkimSigner::canonicalBody("\r\n\r\n"));
        $this->assertSame("a b\r\n", DkimSigner::canonicalBody("a \t b  \r\n\r\n"));
    }
}
