<?php

namespace Tests\Unit;

use App\Http\Controllers\Concerns\ServesInboundAttachments;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** A sender-chosen filename must never make the download a 500. */
class InboundDownloadNameTest extends TestCase
{
    private function safe(string $name): string
    {
        $host = new class
        {
            use ServesInboundAttachments;

            public static function name(string $n): string
            {
                return self::safeDownloadName($n);
            }
        };

        return $host::name($name);
    }

    public function test_slashes_percent_and_control_characters_are_replaced(): void
    {
        $this->assertSame('invoice_2026.pdf', $this->safe('invoice/2026.pdf'));
        $this->assertSame('a_b_c.pdf', $this->safe('a\\b%c.pdf'));
        $this->assertSame('x_y.txt', $this->safe("x\x01y.txt"));
        $this->assertSame('attachment', $this->safe('/'));
        $this->assertSame('résumé.pdf', $this->safe('résumé.pdf'));
    }

    public function test_symfony_accepts_every_result(): void
    {
        foreach (['invoice/2026.pdf', 'a\\b%c.pdf', '../../etc/passwd', '%%%'] as $name) {
            $safe = $this->safe($name);
            $header = HeaderUtils::makeDisposition('attachment', $safe, 'attachment');
            $this->assertStringContainsString('attachment', $header);
        }
    }
}
