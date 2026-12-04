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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List automations (event-triggered email flows) with status (enabled/disabled), trigger event, step count and runs in progress. Use get_automation for the steps.')]
class ListAutomationsTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'list_automations';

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
            $body = $this->dashboard(AutomationController::class, 'index', ['page' => $request->get('page', 1)], method: 'GET');

            return Response::structured($this->page($body, 'automations', fn (array $a) => $a));
        });
    }
}
