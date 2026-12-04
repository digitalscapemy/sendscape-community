<?php

namespace App\Http\Controllers;

use App\Services\GithubAuthConfig;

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
}
