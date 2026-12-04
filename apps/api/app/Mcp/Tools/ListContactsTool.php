<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\ContactController;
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
#[Description('List marketing contacts, newest first, 15 per page. Search by email or name, filter by group or subscription status.')]
class ListContactsTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'list_contacts';

    protected string $ability = 'contacts.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Text in the email, first or last name.'),
            'group_id' => $schema->integer()->description('Only contacts in this group.'),
            'status' => $schema->string()->enum(['subscribed', 'unsubscribed']),
            'page' => $schema->integer()->min(1)->description('Default 1.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $input = $request->validate([
                'search' => ['nullable', 'string', 'max:255'],
                'group_id' => ['nullable', 'integer'],
                'status' => ['nullable', 'in:subscribed,unsubscribed'],
                'page' => ['nullable', 'integer', 'min:1'],
            ]);

            $body = $this->dashboard(ContactController::class, 'index', $input, method: 'GET');

            return Response::structured($this->page($body, 'contacts'));
        });
    }
}
