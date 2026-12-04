<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\BroadcastController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List broadcasts (marketing emails to a contact list), newest first, 20 per page, with status (draft, scheduled, sending, sent, failed, cancelled) and send counts. Bodies are left out; use get_broadcast.')]
class ListBroadcastsTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'list_broadcasts';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $body = $this->dashboard(BroadcastController::class, 'index', ['page' => $request->get('page', 1)], method: 'GET');

            return Response::structured($this->page($body, 'broadcasts', function (array $b) {
                unset($b['html']);

                return $b;
            }));
        });
    }
}
