<?php

namespace App\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A download sink that refuses to grow past $cap bytes. Guzzle's curl
 * handler writes through CURLOPT_WRITEFUNCTION and returns what write()
 * returns; answering 0 makes curl itself abort the transfer
 * (CURLE_WRITE_ERROR), so an endless response never reaches memory -
 * while the request stays on the curl handler, where CURLOPT_RESOLVE
 * pinning and the whole-transfer CURLOPT_TIMEOUT both apply.
 */
final class CappedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    public bool $exceeded = false;

    private int $written = 0;

    public function __construct(private int $cap)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
    }

    public function write($string): int
    {
        $this->written += strlen($string);
        if ($this->written > $this->cap) {
            $this->exceeded = true;

            return 0;
        }

        return $this->stream->write($string);
    }
}
