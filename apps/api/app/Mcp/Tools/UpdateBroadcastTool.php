<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\BroadcastController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Change a DRAFT broadcast. Only the fields you pass change. A scheduled broadcast must be cancelled (cancel_broadcast) before it can be edited.')]
class UpdateBroadcastTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'update_broadcast';

    protected string $ability = 'broadcasts.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'broadcast_id' => $schema->integer()->required(),
            'from_address' => $schema->string()->description('Sender address on a verified domain.'),
            'from_name' => $schema->string(),
            'reply_to' => $schema->string(),
            'subject' => $schema->string(),
            'html' => $schema->string()->description('Full HTML body. Merge tags like {{first_name}} work; an unsubscribe link is added automatically.'),
            'audience_type' => $schema->string()->enum(['all', 'groups', 'segment'])->description('all = every subscribed contact.'),
            'group_ids' => $schema->array()->items($schema->integer())->description('When audience_type=groups.'),
            'segment_id' => $schema->integer()->description('When audience_type=segment.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $broadcast = $this->context()->account->broadcasts()->findOrFail((int) $request->get('broadcast_id'));
            $input = array_intersect_key($request->all(), array_flip(['from_address', 'from_name', 'reply_to', 'subject', 'html', 'audience_type', 'group_ids', 'segment_id']));
            $body = $this->dashboard(BroadcastController::class, 'update', $input, ['broadcast' => $broadcast], 'PATCH');

            return Response::structured($body['data']);
        });
    }
}
