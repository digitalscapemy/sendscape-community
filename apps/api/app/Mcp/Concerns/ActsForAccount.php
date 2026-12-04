<?php

namespace App\Mcp\Concerns;

use App\Mcp\McpContext;
use Throwable;

/**
 * Every tool names the ONE ability it needs ($ability, see McpContext). A tool
 * the connection may not use is hidden from tools/list AND refused on call
 * (laravel/mcp checks shouldRegister() for both), and the ability is checked
 * again inside the tool so it can never run for the wrong account even when
 * reached another way (tests, a future transport).
 */
trait ActsForAccount
{
    public function shouldRegister(): bool
    {
        try {
            return McpContext::current()->allows($this->ability);
        } catch (Throwable) {
            return false;
        }
    }

    protected function context(): McpContext
    {
        $context = McpContext::current();
        $context->authorize($this->ability);

        return $context;
    }
}
