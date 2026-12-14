<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /**
     * Code under test may call set_time_limit() (the batch endpoint sets
     * 120s). That limit outlives the test and, on Windows, counts wall-clock
     * time - so it killed the REST of the suite 120s later (it surfaced on
     * the slower Postgres run). Lift it after every test.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        set_time_limit(0);
    }

    /**
     * Query string an OAuth callback gets when the person started from the
     * register page. Only this lets the callback CREATE an account; without
     * it a new email is bounced to /register?error=no-account.
     */
    protected function signupState(array $extra = []): string
    {
        return $this->loginState($extra + ['signup' => true]);
    }

    /** The nonce the SPA "kept in sessionStorage" for the social helpers. */
    protected const SOCIAL_NONCE = 'test-social-nonce-0123456789abcdefghijkl';

    /**
     * Query string of an OAuth callback started from the login page: the
     * state carries only the SPA's nonce (hashed), which the callback now
     * requires (login CSRF protection, see SocialExchange).
     */
    protected function loginState(array $extra = []): string
    {
        return '?state='.urlencode(Crypt::encryptString(
            json_encode($extra + ['nonce' => hash('sha256', self::SOCIAL_NONCE), 'at' => now()->timestamp])
        ));
    }

    /**
     * Redeem the one-time code from a social callback's redirect, as the SPA
     * does, with the nonce that started the flow.
     */
    protected function exchangeSocialCode(string $location, ?string $nonce = null): TestResponse
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $this->postJson('/api/auth/social/exchange', [
            'code' => $query['code'] ?? '',
            'nonce' => $nonce ?? self::SOCIAL_NONCE,
        ]);
    }
}
