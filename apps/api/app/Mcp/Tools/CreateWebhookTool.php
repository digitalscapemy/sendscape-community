<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\WebhookEndpointController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Models\WebhookEndpoint;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Create a webhook endpoint (a public https URL) that receives the chosen events. The signing secret is returned ONCE - tell the user to store it to verify signatures.')]
class CreateWebhookTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'create_webhook';

    protected string $ability = 'webhooks.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()->description('Public https URL.')->required(),
            'events' => $schema->array()->items($schema->string()->enum(WebhookEndpoint::EVENTS))->required(),
            'description' => $schema->string(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $input = array_intersect_key($request->all(), array_flip(['url', 'events', 'description']));
            $body = $this->dashboard(WebhookEndpointController::class, 'store', $input);

            return Response::structured([
                ...$body['data'],
                'secret' => $body['secret'],
                'note' => 'The secret is shown only this once.',
            ]);
        });
    }
}
