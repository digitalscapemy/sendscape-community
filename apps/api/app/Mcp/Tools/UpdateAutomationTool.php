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

#[Description('Rename, enable/disable, or replace the graph of an automation (steps and connections together). Runs already in progress keep the version they started on. steps = [{key, type, config}], connections = [{from, to, type}]. Types: trigger {event_name}, send_email {from, from_name?, reply_to?, subject, html}, delay {duration: "3 days"}, wait_for_event {event_name, timeout?, filter_rule?} (branches event_received / timeout), condition {type: rule|and|or, field: event.x|contact.x|wait_events.name.x, operator, value | {var}} (branches condition_met / condition_not_met), contact_update {first_name?, last_name?, properties?, unsubscribed?: true}, add_to_group / remove_from_group {group_id}, contact_delete {}, webhook {url, secret?, headers?}. Connection type defaults to default.')]
class UpdateAutomationTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'update_automation';

    protected string $ability = 'automations.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'automation_id' => $schema->integer()->required(),
            'name' => $schema->string(),
            'status' => $schema->string()->enum(['enabled', 'disabled']),
            'steps' => $schema->array()->items($schema->object()),
            'connections' => $schema->array()->items($schema->object()),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $automation = $this->context()->account->automations()->findOrFail((int) $request->get('automation_id'));
            $input = array_intersect_key($request->all(), array_flip(['name', 'steps', 'connections', 'status']));
            $body = $this->dashboard(AutomationController::class, 'update', $input, ['automation' => $automation], 'PATCH');

            return Response::structured($body['data']);
        });
    }
}
