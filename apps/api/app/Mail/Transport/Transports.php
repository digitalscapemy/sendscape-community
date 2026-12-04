<?php

namespace App\Mail\Transport;

/** Shortcuts onto the configured MailTransport driver. */
final class Transports
{
    public static function current(): MailTransport
    {
        return app(MailTransport::class);
    }

    /** Whether the configured driver offers a Capability::* feature. */
    public static function supports(string $capability): bool
    {
        return self::current()->supports($capability);
    }

    private function __construct() {}
}
