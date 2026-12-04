<?php

namespace Tests\Unit;

use App\Services\SesClient;
use Tests\TestCase;

/**
 * The SES request contract, on a client-free fake. What SesClient hands the
 * SDK is the only place the SESv2 field names live, so pin them.
 */
class SesClientArgsTest extends TestCase
{
    protected function client(): SesClient
    {
        return new class extends SesClient
        {
            public function __construct() {}
        };
    }

    protected function args(array $options = [], ?array $headers = null, ?string $replyTo = null, ?string $tenant = null): array
    {
        return $this->client()->simpleEmailArgs('from@example.com', ['to@example.com'], 'Hi', '<p>Hi</p>', null, $replyTo, $tenant, $headers, $options);
    }

    public function test_the_broadcast_shape_is_unchanged(): void
    {
        // Position-8 system headers + position-6 reply-to, no options: the
        // exact array the broadcast path produced before options existed.
        $args = $this->args([], [
            'List-Unsubscribe' => '<https://x/u>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ], 'reply@example.com', 'user-1');

        $this->assertSame([
            'FromEmailAddress' => 'from@example.com',
            'Destination' => ['ToAddresses' => ['to@example.com']],
            'Content' => [
                'Simple' => [
                    'Subject' => ['Data' => 'Hi', 'Charset' => 'UTF-8'],
                    'Body' => ['Html' => ['Data' => '<p>Hi</p>', 'Charset' => 'UTF-8']],
                    'Headers' => [
                        ['Name' => 'List-Unsubscribe', 'Value' => '<https://x/u>'],
                        ['Name' => 'List-Unsubscribe-Post', 'Value' => 'List-Unsubscribe=One-Click'],
                    ],
                ],
            ],
            'ReplyToAddresses' => ['reply@example.com'],
            'TenantName' => 'user-1',
        ], $args);
    }

    public function test_cc_and_bcc_are_separate_destination_lists_and_absent_when_empty(): void
    {
        $args = $this->args(['cc' => ['c@example.com'], 'bcc' => ['b1@example.com', 'b2@example.com']]);

        $this->assertSame([
            'ToAddresses' => ['to@example.com'],
            'CcAddresses' => ['c@example.com'],
            'BccAddresses' => ['b1@example.com', 'b2@example.com'],
        ], $args['Destination']);

        $this->assertSame(['ToAddresses' => ['to@example.com']], $this->args(['cc' => [], 'bcc' => []])['Destination']);
    }

    public function test_reply_to_list_merges_with_the_positional_reply_to(): void
    {
        $args = $this->args(['reply_to' => ['a@example.com', 'b@example.com', 'a@example.com']], null, 'a@example.com');

        $this->assertSame(['a@example.com', 'b@example.com'], $args['ReplyToAddresses']);
        $this->assertArrayNotHasKey('ReplyToAddresses', $this->args());
    }

    public function test_system_headers_win_over_customer_headers_and_the_total_is_capped(): void
    {
        $customer = ['list-unsubscribe' => 'spoof'];
        for ($i = 1; $i <= 20; $i++) {
            $customer["X-Custom-{$i}"] = "v{$i}";
        }

        $args = $this->args(['headers' => $customer], ['List-Unsubscribe' => '<https://x/u>']);
        $headers = $args['Content']['Simple']['Headers'];

        $this->assertCount(SesClient::MAX_HEADERS, $headers);
        $this->assertSame(['Name' => 'List-Unsubscribe', 'Value' => '<https://x/u>'], $headers[0]);
        $this->assertSame('X-Custom-1', $headers[1]['Name']);
        $this->assertNotContains('spoof', array_column($headers, 'Value'));
    }

    public function test_attachments_map_to_the_ses_shape(): void
    {
        $args = $this->args(['attachments' => [
            ['content' => "\x89PNG raw bytes", 'filename' => 'logo.png', 'content_type' => 'image/png', 'content_id' => 'logo'],
            ['content' => '%PDF-1.4', 'filename' => 'invoice.pdf'],
        ]]);

        $this->assertSame([
            [
                'RawContent' => "\x89PNG raw bytes",
                'FileName' => 'logo.png',
                'ContentType' => 'image/png',
                'ContentId' => 'logo',
                'ContentDisposition' => 'INLINE',
                'ContentTransferEncoding' => 'BASE64',
            ],
            [
                'RawContent' => '%PDF-1.4',
                'FileName' => 'invoice.pdf',
                'ContentDisposition' => 'ATTACHMENT',
                'ContentTransferEncoding' => 'BASE64',
            ],
        ], $args['Content']['Simple']['Attachments']);
    }

    public function test_tags_become_email_tags(): void
    {
        $args = $this->args(['tags' => [['name' => 'category', 'value' => 'welcome']]]);

        $this->assertSame([['Name' => 'category', 'Value' => 'welcome']], $args['EmailTags']);
        $this->assertArrayNotHasKey('EmailTags', $this->args());
    }

    public function test_configuration_set_and_tracking_override_are_emitted_only_with_a_set(): void
    {
        $args = $this->args(['configuration_set' => 'sendscape-v1', 'tracking' => ['opens' => true, 'clicks' => false]]);

        $this->assertSame('sendscape-v1', $args['ConfigurationSetName']);
        // FeatureStatus is a string enum in the SES model, never a boolean.
        $this->assertSame(['Tracking' => ['OpenTrackingEnabled' => 'ENABLED', 'ClickTrackingEnabled' => 'DISABLED']], $args['ConfigurationOverrides']);

        // Tracking without a set means nothing - a set-less send has no destination to override.
        $without = $this->args(['tracking' => ['opens' => true, 'clicks' => true]]);
        $this->assertArrayNotHasKey('ConfigurationSetName', $without);
        $this->assertArrayNotHasKey('ConfigurationOverrides', $without);

        // A set without tracking keys sends the set alone.
        $bare = $this->args(['configuration_set' => 'sendscape-v1']);
        $this->assertSame('sendscape-v1', $bare['ConfigurationSetName']);
        $this->assertArrayNotHasKey('ConfigurationOverrides', $bare);

        $this->assertArrayNotHasKey('ConfigurationSetName', $this->args(['configuration_set' => '']));
    }

    public function test_raw_send_carries_the_same_configuration_keys(): void
    {
        $client = $this->client();

        // Today's shape, byte for byte, when no options are given.
        $this->assertSame([
            'Content' => ['Raw' => ['Data' => 'raw-mime']],
            'Destination' => ['ToAddresses' => ['a@dest.com', 'b@dest.com']],
            'TenantName' => 'user-1',
        ], $client->rawEmailArgs('raw-mime', ['a@dest.com', 'b@dest.com'], 'user-1'));

        $args = $client->rawEmailArgs('raw-mime', ['a@dest.com'], null, ['configuration_set' => 'sendscape-v1', 'tracking' => ['opens' => false, 'clicks' => true]]);
        $this->assertArrayNotHasKey('TenantName', $args);
        $this->assertSame('sendscape-v1', $args['ConfigurationSetName']);
        $this->assertSame(['Tracking' => ['OpenTrackingEnabled' => 'DISABLED', 'ClickTrackingEnabled' => 'ENABLED']], $args['ConfigurationOverrides']);
    }
}
