<?php

namespace Tests\Unit;

use App\Support\ProviderText;
use PHPUnit\Framework\TestCase;

class ProviderTextTest extends TestCase
{
    public function test_provider_names_and_hosts_are_removed(): void
    {
        $out = ProviderText::scrub('Amazon SES has suppressed sending to this address because it has a recent history of bouncing as an invalid address. smtp; 550 rejected by a48-93.smtp-out.amazonses.com (AWS)');

        $this->assertStringNotContainsStringIgnoringCase('amazon', $out);
        $this->assertStringNotContainsString('SES', $out);
        $this->assertStringNotContainsString('AWS', $out);
        $this->assertStringContainsString('Sendscape has suppressed sending', $out);
        $this->assertStringContainsString('mail.'.\App\Support\Brand::host(), $out);
    }

    public function test_ordinary_diagnostics_and_recipient_domains_are_untouched(): void
    {
        $text = 'smtp; 550 5.1.1 <someone@amazon.com>: Recipient address rejected: User unknown';

        $this->assertSame($text, ProviderText::scrub($text));
        $this->assertNull(ProviderText::scrub(null));
    }
}
