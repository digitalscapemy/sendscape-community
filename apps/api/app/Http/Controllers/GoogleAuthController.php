<?php

namespace App\Http\Controllers;

use App\Services\GoogleAuthConfig;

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
}
