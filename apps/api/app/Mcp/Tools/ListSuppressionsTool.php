<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\SuppressionController;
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
#[Description('List suppressed addresses (never emailed again by this account): hard bounces, spam complaints and manual entries. 50 per page; search by address.')]
class ListSuppressionsTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'list_suppressions';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string(),
            'page' => $schema->integer()->min(1),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $input = array_intersect_key($request->all(), array_flip(['search', 'page']));
            $body = $this->dashboard(SuppressionController::class, 'index', $input, method: 'GET');

            return Response::structured($this->page($body, 'suppressions', fn (array $s) => [
                'id' => $s['id'],
                'address' => $s['address'],
                'reason' => $s['reason'],
                'detail' => $s['detail'] ?? null,
                'created_at' => $s['created_at'],
            ]));
        });
    }
}
