<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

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
        return '?state='.urlencode(\Illuminate\Support\Facades\Crypt::encryptString(
            json_encode($extra + ['signup' => true, 'at' => now()->timestamp])
        ));
    }
}
