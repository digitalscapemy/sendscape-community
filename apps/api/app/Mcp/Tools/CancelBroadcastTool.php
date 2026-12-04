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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Cancel a SCHEDULED broadcast before it goes out. It returns to draft and can be edited or rescheduled. A broadcast that is already sending cannot be stopped.')]
class CancelBroadcastTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'cancel_broadcast';

    protected string $ability = 'broadcasts.write';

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
            $body = $this->dashboard(BroadcastController::class, 'cancel', [], ['broadcast' => $broadcast]);
            $data = $body['data'];
            unset($data['html']);

            return Response::structured($data);
        });
    }
}
