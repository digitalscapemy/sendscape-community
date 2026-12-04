<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * The SESv2 request shapes this codebase depends on, read from the installed
 * SDK's API model. A `composer update` that drops or renames one of these
 * would otherwise surface as a BadRequest from AWS in production - the
 * per-message tracking override in particular only exists from
 * aws-sdk-php 3.39x (SendEmail.ConfigurationOverrides), which is why the
 * constraint was bumped to ^3.394 on 2026-09-09.
 */
class SesSdkShapeTest extends TestCase
{
    /** @var array<string, mixed> */
    protected static array $model;

    protected function setUp(): void
    {
        parent::setUp();
        self::$model ??= include base_path('vendor/aws/aws-sdk-php/src/data/sesv2/2019-09-27/api-2.json.php');
    }

    /** @return array<int, string> */
    protected function members(string $shape): array
    {
        return array_keys(self::$model['shapes'][$shape]['members'] ?? []);
    }

    public function test_send_email_carries_the_configuration_set_tenant_and_tracking_override(): void
    {
        $members = $this->members('SendEmailRequest');

        foreach (['ConfigurationSetName', 'TenantName', 'EmailTags', 'ConfigurationOverrides'] as $member) {
            $this->assertContains($member, $members, "SendEmailRequest.{$member}");
        }

        $this->assertSame(['Tracking'], $this->members('ConfigurationOverrides'));
        $this->assertSame(['OpenTrackingEnabled', 'ClickTrackingEnabled'], $this->members('TrackingConfigurationOverrides'));
        // Not booleans: SesClient::applyConfigurationSet() must send these strings.
        $this->assertSame(['ENABLED', 'DISABLED'], self::$model['shapes']['FeatureStatus']['enum']);
    }

    public function test_every_operation_the_setup_and_audit_commands_call_exists(): void
    {
        foreach ([
            'CreateConfigurationSet', 'GetConfigurationSet',
            'CreateConfigurationSetEventDestination', 'GetConfigurationSetEventDestinations', 'UpdateConfigurationSetEventDestination',
            'CreateTenant', 'CreateTenantResourceAssociation', 'DeleteTenantResourceAssociation',
            'ListTenantResources', 'ListTenants', 'GetTenant',
            'PutSuppressedDestination', 'DeleteSuppressedDestination', 'PutTenantSuppressionAttributes',
        ] as $operation) {
            $this->assertArrayHasKey($operation, self::$model['operations'], $operation);
        }

        $this->assertSame(
            ['SEND', 'REJECT', 'BOUNCE', 'COMPLAINT', 'DELIVERY', 'OPEN', 'CLICK', 'RENDERING_FAILURE', 'DELIVERY_DELAY', 'SUBSCRIPTION'],
            self::$model['shapes']['EventType']['enum'],
        );
        // Model enum only - on the wire ListTenantResources answers `identity` /
        // `configuration-set`, which is why AuditSesTenants classifies by ARN.
        $this->assertSame(['EMAIL_IDENTITY', 'CONFIGURATION_SET', 'EMAIL_TEMPLATE'], self::$model['shapes']['ResourceType']['enum']);
        $this->assertContains('TopicArn', $this->members('SnsDestination'));
    }

    /** Per-tenant suppression lists (2026-09-12): the TenantName parameter rides on the existing entry operations. */
    public function test_tenant_level_suppression_shapes(): void
    {
        $this->assertContains('TenantName', $this->members('PutSuppressedDestinationRequest'));
        $this->assertContains('TenantName', $this->members('DeleteSuppressedDestinationRequest'));
        $this->assertContains('SuppressionAttributes', $this->members('Tenant'));
        $this->assertEqualsCanonicalizing(['TenantName', 'SuppressedReasons', 'SuppressionScope'], $this->members('PutTenantSuppressionAttributesRequest'));
        $this->assertSame(['ACCOUNT', 'TENANT'], self::$model['shapes']['SuppressionListScope']['enum']);
        $this->assertSame(['BOUNCE', 'COMPLAINT'], self::$model['shapes']['SuppressionListReason']['enum']);
    }
}
