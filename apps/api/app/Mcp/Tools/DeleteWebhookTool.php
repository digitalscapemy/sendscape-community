<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\WebhookEndpointController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\Concerns\RequiresConfirmation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[Description('Delete a webhook endpoint; it stops receiving events immediately. Two steps (confirm).')]
class DeleteWebhookTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors, RequiresConfirmation;

    protected string $name = 'delete_webhook';

    protected string $ability = 'webhooks.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => $schema->integer()->required(),
            'confirm' => $schema->boolean()->description('Leave out first to get a preview; pass true only after the user agreed.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $endpoint = $this->context()->account->webhookEndpoints()->findOrFail((int) $request->get('webhook_id'));

            if (! $this->confirmed($request)) {
                return $this->needsConfirmation("Delete the webhook endpoint {$endpoint->url}. It will stop receiving events.", $endpoint->present());
            }

            $this->dashboard(WebhookEndpointController::class, 'destroy', [], ['endpoint' => $endpoint], 'DELETE');

            return Response::text("Deleted webhook endpoint {$endpoint->url}.");
        });
    }
}
