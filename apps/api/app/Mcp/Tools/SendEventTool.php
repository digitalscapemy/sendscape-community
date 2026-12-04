<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\EventController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Send a custom event for a contact (by email or contact_id), exactly like POST /v1/events/send: enabled automations with this trigger start a run, and runs waiting for it resume. A new email becomes a contact. This can send real email; use delivered@sandbox.sendscape.ai to test.')]
class SendEventTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'send_event';

    protected string $ability = 'automations.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'event' => $schema->string()->required()->description('Event name, e.g. user.created'),
            'email' => $schema->string(),
            'contact_id' => $schema->integer(),
            'payload' => $schema->object()->description('Custom data for variables and conditions.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $input = array_intersect_key($request->all(), array_flip(['event', 'email', 'contact_id', 'payload']));
            $body = $this->dashboard(EventController::class, 'send', $input);

            return Response::structured($body['data']);
        });
    }
}
