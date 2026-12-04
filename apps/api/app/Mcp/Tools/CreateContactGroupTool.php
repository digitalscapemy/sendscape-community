<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\ContactGroupController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Create a contact group (a tag contacts can be put in, e.g. "Newsletter" or "Customers"). Reuse an existing group from list_contact_groups where one fits.')]
class CreateContactGroupTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'create_contact_group';

    protected string $ability = 'contacts.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Up to 60 characters, unique in the account.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();
            $body = $this->dashboard(ContactGroupController::class, 'store', ['name' => $request->get('name')]);

            return Response::structured($body['data']);
        });
    }
}
