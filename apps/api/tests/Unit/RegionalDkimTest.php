<?php

namespace Tests\Unit;

use App\Models\Domain;
use App\Services\DnsLookup;
use App\Services\DomainConnectService;
use App\Support\SesRegions;
use Tests\TestCase;

/**
 * Newer SES regions (ap-southeast-5) publish Easy DKIM keys under a regional
 * host. A CNAME to dkim.amazonses.com there never verifies (podscape.ai,
 * 2026-11-14), and the Domain Connect template hardcodes that host.
 */
class RegionalDkimTest extends TestCase
{
    public function test_dkim_target_follows_the_domains_region(): void
    {
        config(['services.ses.region' => 'ap-southeast-1']);

        $my = new Domain(['domain' => 'example.my']);
        $my->region = 'ap-southeast-5';
        $my->dkim_tokens = ['aaa'];

        $sg = new Domain(['domain' => 'example.com']);
        $sg->region = 'ap-southeast-1';
        $sg->dkim_tokens = ['bbb'];

        $this->assertSame('aaa.dkim.ap-southeast-5.amazonses.com', $my->dnsRecords()[0]['value']);
        $this->assertSame('bbb.dkim.amazonses.com', $sg->dnsRecords()[0]['value']);
        $this->assertSame(SesRegions::DEFAULT_DKIM_DOMAIN, SesRegions::dkimDomain('us-east-1'));
    }

    public function test_domain_connect_is_not_offered_for_a_regional_dkim_host_without_a_template(): void
    {
        config([
            'services.domain_connect.regional_services' => [],
            'services.ses.region' => 'ap-southeast-1',
            'services.domain_connect.private_key' => 'x',
            'services.ses.mail_from_subdomain' => 'send',
        ]);

        $domain = new Domain(['domain' => 'example.my']);
        $domain->region = 'ap-southeast-5';
        $domain->dkim_tokens = ['a', 'b', 'c'];
        $domain->mail_from_domain = 'send.example.my';

        $service = new DomainConnectService($this->createMock(DnsLookup::class));

        $this->assertSame(['supported' => false], $service->statusFor($domain));
    }

    public function test_malaysia_uses_its_own_template(): void
    {
        config(['services.ses.region' => 'ap-southeast-1']);
        $service = new DomainConnectService($this->createMock(DnsLookup::class));

        $my = new Domain(['domain' => 'example.my']);
        $my->region = 'ap-southeast-5';
        $sg = new Domain(['domain' => 'example.sg']);
        $sg->region = 'ap-southeast-1';
        $jp = new Domain(['domain' => 'example.jp']);
        $jp->region = 'ap-northeast-1';

        $this->assertSame('email-my', $service->serviceIdFor($my));
        $this->assertSame('email', $service->serviceIdFor($sg));
        $this->assertSame('email', $service->serviceIdFor($jp));
    }
}
