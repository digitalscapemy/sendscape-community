<?php

namespace App\Http\Controllers;

use App\Services\GithubAuthConfig;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * GitHub sign-in. The whole flow lives in SocialAuthController.
 */
class GithubAuthController extends SocialAuthController
{
    public function __construct(GithubAuthConfig $config)
    {
        parent::__construct($config);
    }

    protected function idColumn(): string
    {
        return 'github_id';
    }

    /**
     * Socialite's GitHub provider requests the user:email scope and replaces
     * the profile email with the PRIMARY address flagged VERIFIED by
     * /user/emails (null when there is none), so getEmail() already is the
     * primary verified address.
     */
    protected function verifiedEmail(SocialiteUser $social): ?string
    {
        return $social->getEmail() ?: null;
    }
}
