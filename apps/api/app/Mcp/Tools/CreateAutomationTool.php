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

#[Description('Create an automation. It is saved DISABLED unless status=enabled and every step is complete. steps = [{key, type, config}], connections = [{from, to, type}]. Types: trigger {event_name}, send_email {from, from_name?, reply_to?, subject, html}, delay {duration: "3 days"}, wait_for_event {event_name, timeout?, filter_rule?} (branches event_received / timeout), condition {type: rule|and|or, field: event.x|contact.x|wait_events.name.x, operator, value | {var}} (branches condition_met / condition_not_met), contact_update {first_name?, last_name?, properties?, unsubscribed?: true}, add_to_group / remove_from_group {group_id}, contact_delete {}, webhook {url, secret?, headers?}. Connection type defaults to default.')]
class CreateAutomationTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'create_automation';

    protected string $ability = 'automations.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'steps' => $schema->array()->items($schema->object())->description('Graph steps; exactly one trigger.'),
            'connections' => $schema->array()->items($schema->object()),
            'status' => $schema->string()->enum(['enabled', 'disabled']),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $input = array_intersect_key($request->all(), array_flip(['name', 'steps', 'connections', 'status']));
            $body = $this->dashboard(AutomationController::class, 'store', $input);

            return Response::structured($body['data']);
        });
    }
}
