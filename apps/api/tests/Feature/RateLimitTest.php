<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * H2 - auth endpoints must be rate limited so credential brute force and
 * account-creation spam are bounded.
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Rate-limit state lives in the cache; isolate this test from others.
        Cache::flush();
    }

    public function test_login_is_throttled_after_repeated_attempts(): void
    {
        $payload = ['email' => 'brute@example.com', 'password' => 'wrong-password'];

        // The per-email limiter allows 5 attempts a minute.
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', $payload)->assertStatus(422);
        }

        $this->postJson('/api/auth/login', $payload)->assertStatus(429);
    }
}
