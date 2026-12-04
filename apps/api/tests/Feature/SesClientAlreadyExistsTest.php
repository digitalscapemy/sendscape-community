<?php

namespace Tests\Feature;

use App\Services\SesClient;
use Aws\CommandInterface;
use Aws\Result;
use Aws\SesV2\Exception\SesV2Exception;
use Mockery;
use Tests\TestCase;

/**
 * SES identities are account-wide, so createEmailIdentity can fail with
 * AlreadyExistsException (the identity was added earlier, restored, or created
 * by another tenant). That must NOT surface as a 500 when a customer adds the
 * domain - we reuse the existing DKIM tokens and let verify() gate ownership.
 */
class SesClientAlreadyExistsTest extends TestCase
{
    public function test_create_reuses_existing_tokens_when_identity_already_exists(): void
    {
        config([
            'services.ses.region' => 'ap-southeast-1',
            'services.ses.key' => 'test-key',
            'services.ses.secret' => 'test-secret',
        ]);

        $ses = new SesClient;

        $awsClient = Mockery::mock(\Aws\SesV2\SesV2Client::class);
        $awsClient->shouldReceive('createEmailIdentity')->andThrow(
            new SesV2Exception('Email identity acme-events.com already exist', Mockery::mock(CommandInterface::class), ['code' => 'AlreadyExistsException'])
        );
        $awsClient->shouldReceive('getEmailIdentity')->andReturn(new Result([
            'VerifiedForSendingStatus' => false,
            'DkimAttributes' => ['Status' => 'PENDING', 'Tokens' => ['tok1', 'tok2', 'tok3']],
        ]));

        // Swap the internal AWS client for the mock.
        (new \ReflectionProperty(SesClient::class, 'client'))->setValue($ses, $awsClient);

        $out = $ses->createDomainIdentity('acme-events.com');

        $this->assertSame(['tok1', 'tok2', 'tok3'], $out['tokens']);
        $this->assertSame('PENDING', $out['status']);
    }

    public function test_create_rethrows_other_aws_errors(): void
    {
        config([
            'services.ses.region' => 'ap-southeast-1',
            'services.ses.key' => 'test-key',
            'services.ses.secret' => 'test-secret',
        ]);

        $ses = new SesClient;

        $awsClient = Mockery::mock(\Aws\SesV2\SesV2Client::class);
        $awsClient->shouldReceive('createEmailIdentity')->andThrow(
            new SesV2Exception('denied', Mockery::mock(CommandInterface::class), ['code' => 'AccessDeniedException'])
        );

        (new \ReflectionProperty(SesClient::class, 'client'))->setValue($ses, $awsClient);

        $this->expectException(SesV2Exception::class);
        $ses->createDomainIdentity('acme-events.com');
    }
}
