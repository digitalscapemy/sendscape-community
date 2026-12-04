<?php

namespace App\Mcp\Concerns;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Irreversible tools (send a broadcast, delete a contact, remove a
 * suppression, delete a webhook) run in two steps. Without `confirm: true`
 * they change nothing and return a preview of what WOULD happen, telling the
 * model to show it to the user. Only a second call with confirm=true acts.
 * Tool annotations are hints a client may ignore; this is enforced here.
 */
trait RequiresConfirmation
{
    protected function confirmed(Request $request): bool
    {
        return $request->boolean('confirm');
    }

    /** @param  array<string, mixed>  $preview */
    protected function needsConfirmation(string $summary, array $preview = []): Response|ResponseFactory
    {
        return Response::structured([
            'confirmation_required' => true,
            'summary' => $summary,
            'preview' => $preview,
            'next_step' => 'Nothing has been done yet. Show this summary to the user and ask them to confirm. Only if they agree, call this tool again with the same arguments plus confirm=true.',
        ]);
    }
}
