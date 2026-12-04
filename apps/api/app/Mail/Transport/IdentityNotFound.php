<?php

namespace App\Mail\Transport;

/** The transport holds no identity for the domain asked about. */
class IdentityNotFound extends \RuntimeException
{
    public static function for(string $domain): self
    {
        return new self("No sending identity exists for {$domain}.");
    }
}
