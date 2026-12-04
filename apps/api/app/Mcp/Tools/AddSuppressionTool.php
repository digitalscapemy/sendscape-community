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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Suppress an address so this account never emails it again (transactional and broadcasts). Use when someone asks not to be contacted.')]
class AddSuppressionTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'add_suppression';

    protected string $ability = 'suppressions.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'address' => $schema->string()->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $body = $this->dashboard(SuppressionController::class, 'store', ['address' => $request->get('address')]);
            $s = $body['data'];

            return Response::structured(['id' => $s['id'], 'address' => $s['address'], 'reason' => $s['reason']]);
        });
    }
}
