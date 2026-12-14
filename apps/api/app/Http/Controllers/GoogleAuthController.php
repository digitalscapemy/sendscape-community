<?php

namespace App\Http\Controllers;

use App\Services\GoogleAuthConfig;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Google sign-in. The whole flow lives in SocialAuthController.
 */
class GoogleAuthController extends SocialAuthController
{
    public function __construct(GoogleAuthConfig $config)
    {
        parent::__construct($config);
    }

    protected function idColumn(): string
    {
        return 'google_id';
    }

    /**
     * Only when Google itself says the address is verified. A Google account
     * can carry an unverified address (typed in at sign-up, never confirmed),
     * and matching on it would hand over whatever Sendscape account owns that
     * email. Strictly the boolean true from the userinfo response - anything
     * else, including a missing field, counts as unverified.
     */
    protected function verifiedEmail(SocialiteUser $social): ?string
    {
        $raw = method_exists($social, 'getRaw') ? $social->getRaw() : [];

        return ($raw['email_verified'] ?? null) === true ? ($social->getEmail() ?: null) : null;
    }
}
