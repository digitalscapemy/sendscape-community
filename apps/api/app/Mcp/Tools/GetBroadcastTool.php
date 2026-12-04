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
#[Description('Get one broadcast: content, audience, status, recipient counts and, for drafts, how many contacts it would reach now.')]
class GetBroadcastTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'get_broadcast';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'broadcast_id' => $schema->integer()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $broadcast = $this->context()->account->broadcasts()->findOrFail((int) $request->get('broadcast_id'));
            $body = $this->dashboard(BroadcastController::class, 'show', [], ['broadcast' => $broadcast], 'GET');

            return Response::structured($body['data']);
        });
    }
}
