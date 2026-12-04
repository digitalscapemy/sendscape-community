<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\WebhookEndpointController;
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
#[Description('List webhook endpoints: the URLs Sendscape POSTs email and suppression events to, which events each receives, and whether it is enabled.')]
class ListWebhooksTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'list_webhooks';

    protected string $ability = 'webhooks.read';

    public function schema(JsonSchema $schema): array
    {
        return [
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () {
            $this->context();
            $body = $this->dashboard(WebhookEndpointController::class, 'index', method: 'GET');

            return Response::structured(['webhooks' => $body['data']]);
        });
    }
}
