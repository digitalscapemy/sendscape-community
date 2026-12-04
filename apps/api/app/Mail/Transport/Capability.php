<?php

namespace App\Mail\Transport;

/**
 * Optional features a MailTransport may offer. Callers check
 * MailTransport::supports() before reaching for provider-only machinery, so
 * a driver without the feature simply skips that step.
 */
final class Capability
{
    /** Per-customer reputation isolation (SES tenants). */
    public const TENANTS = 'tenants';

    /** Configuration sets carrying event destinations and tracking. */
    public const CONFIGURATION_SETS = 'configuration_sets';

    /** Open/click tracking on a custom domain (SES configuration sets). */
    public const TRACKING_DOMAINS = 'tracking_domains';

    /** Per-identity bounce/complaint/delivery notification topics. */
    public const NOTIFICATION_TOPICS = 'notification_topics';

    /** Receiving mail on customer domains. */
    public const RECEIVING = 'receiving';

    /** Delivered/bounced/complained events reported back by the provider. */
    public const DELIVERY_EVENTS = 'delivery_events';

    /** A custom MAIL FROM (Return-Path) domain on the identity. */
    public const MAIL_FROM = 'mail_from';

    /** A provider-side suppression list mirrored from ours. */
    public const PROVIDER_SUPPRESSION = 'provider_suppression';

    private function __construct() {}
}
