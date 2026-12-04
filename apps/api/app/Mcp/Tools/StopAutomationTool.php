<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\AutomationController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Stop an automation: no new runs start. Runs already in progress finish.')]
class StopAutomationTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'stop_automation';

    protected string $ability = 'automations.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'automation_id' => $schema->integer()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $automation = $this->context()->account->automations()->findOrFail((int) $request->get('automation_id'));
            $body = $this->dashboard(AutomationController::class, 'stop', [], ['automation' => $automation]);

            return Response::structured($body['data']);
        });
    }
}
