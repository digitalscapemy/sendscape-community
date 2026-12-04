<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiKey;
use App\Models\User;

class McpHeldAccountTest extends McpTestCase
{
    public function test_a_held_account_cannot_use_mcp(): void
    {
        $user = User::factory()->create();
        [, $plaintext] = ApiKey::mint($user, 'agent');
        $user->forceFill(['held_at' => now()])->save();

        $this->mcp($plaintext, 'tools/list')->assertForbidden()->assertJsonPath('error', 'account_under_review');
    }
}
