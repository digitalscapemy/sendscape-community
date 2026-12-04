<?php

namespace App\Services;

use Laravel\Socialite\Two\GoogleProvider;

/**
 * Google sign-in configuration. All resolution rules live in SocialAuthConfig.
 */
class GoogleAuthConfig extends SocialAuthConfig
{
    public function key(): string
    {
        return 'google';
    }

    protected function providerClass(): string
    {
        return GoogleProvider::class;
    }
}
