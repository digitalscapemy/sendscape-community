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
#[Description('Recent delivery attempts for one webhook endpoint (status, response code, attempts), 50 per page. Use it to debug an endpoint that is not receiving events.')]
class ListWebhookDeliveriesTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'list_webhook_deliveries';

    protected string $ability = 'webhooks.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => $schema->integer()->required(),
            'status' => $schema->string()->enum(['pending', 'delivered', 'failed']),
            'page' => $schema->integer()->min(1),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $endpoint = $this->context()->account->webhookEndpoints()->findOrFail((int) $request->get('webhook_id'));
            $input = array_intersect_key($request->all(), array_flip(['status', 'page']));
            $body = $this->dashboard(WebhookEndpointController::class, 'deliveries', $input, ['endpoint' => $endpoint], 'GET');

            return Response::structured($this->page($body, 'deliveries'));
        });
    }
}
