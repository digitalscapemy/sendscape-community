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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('How many subscribed contacts an audience reaches right now: everyone, some groups, or a segment.')]
class CountBroadcastAudienceTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'count_broadcast_audience';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'audience_type' => $schema->string()->enum(['all', 'groups', 'segment'])->required(),
            'group_ids' => $schema->array()->items($schema->integer()),
            'segment_id' => $schema->integer(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $input = array_intersect_key($request->all(), array_flip(['audience_type', 'group_ids', 'segment_id']));
            $body = $this->dashboard(BroadcastController::class, 'audienceCount', $input, method: 'GET');

            return Response::structured($body['data']);
        });
    }
}
