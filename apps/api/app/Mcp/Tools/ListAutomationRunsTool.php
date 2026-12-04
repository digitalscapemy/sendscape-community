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
#[Description('Runs of one automation, newest first: contact, status (running, waiting, completed, failed, cancelled), current step and timing.')]
class ListAutomationRunsTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'list_automation_runs';

    protected string $ability = 'contacts.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'automation_id' => $schema->integer()->required(),
            'status' => $schema->string()->enum(['running', 'waiting', 'completed', 'failed', 'cancelled']),
            'page' => $schema->integer()->min(1),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $automation = $this->context()->account->automations()->findOrFail((int) $request->get('automation_id'));
            $input = array_filter(['status' => $request->get('status'), 'page' => $request->get('page', 1)]);
            $body = $this->dashboard(AutomationController::class, 'runs', $input, ['automation' => $automation], 'GET');

            return Response::structured($this->page($body, 'runs', fn (array $r) => $r));
        });
    }
}
