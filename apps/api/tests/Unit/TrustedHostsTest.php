<?php

namespace Tests\Unit;

use Illuminate\Http\Middleware\TrustHosts;
use Tests\TestCase;

/**
 * The middleware is inert under tests (Laravel skips it), so this pins the
 * PATTERNS bootstrap/app.php hands it: anchored, health-check hosts allowed,
 * spoofs refused.
 */
class TrustedHostsTest extends TestCase
{
    protected function hostIsTrusted(string $host): bool
    {
        foreach (array_filter(app(TrustHosts::class)->hosts()) as $pattern) {
            // Same test Symfony's Request::setTrustedHosts applies.
            if (preg_match('{'.$pattern.'}i', $host)) {
                return true;
            }
        }

        return false;
    }

    public function test_the_public_hosts_and_health_check_hosts_are_trusted(): void
    {
        foreach (['sendscape.ai', 'api.sendscape.ai', 'localhost', '127.0.0.1'] as $host) {
            $this->assertTrue($this->hostIsTrusted($host), "$host should be trusted");
        }
    }

    public function test_lookalike_hosts_are_refused(): void
    {
        foreach (['sendscapeXai.com', 'evil-sendscape.ai', 'sendscape.ai.attacker.com', 'localhost.attacker.com'] as $host) {
            $this->assertFalse($this->hostIsTrusted($host), "$host should NOT be trusted");
        }
    }
}
