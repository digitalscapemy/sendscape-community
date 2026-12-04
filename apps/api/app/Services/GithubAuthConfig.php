<?php

namespace App\Services;

use Laravel\Socialite\Two\GithubProvider;

/**
 * GitHub sign-in configuration. All resolution rules live in SocialAuthConfig.
 *
 * Socialite's GitHub provider asks for the user:email scope by default and
 * then replaces the profile email with the account's PRIMARY, VERIFIED address
 * (or null when there is none). That is what makes it safe to treat the email
 * like Google's: an unverified GitHub email never reaches account matching.
 */
class GithubAuthConfig extends SocialAuthConfig
{
    public function key(): string
    {
        return 'github';
    }

    protected function providerClass(): string
    {
        return GithubProvider::class;
    }
}
