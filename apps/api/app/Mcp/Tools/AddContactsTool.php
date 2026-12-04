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

#[Description('Add up to 500 contacts at once, optionally into groups. Addresses that already exist are left as they are (counted as duplicates) but are still added to the given groups. Rows over the plan contact limit are skipped and counted. Use update_contact to change an existing contact.')]
class AddContactsTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'add_contacts';

    protected string $ability = 'contacts.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'contacts' => $schema->array()->items($schema->object([
                'email' => $schema->string()->required(),
                'first_name' => $schema->string(),
                'last_name' => $schema->string(),
                'properties' => $schema->object()->description('Custom fields, e.g. {"plan": "pro"}. Usable as merge tags.'),
            ]))->max(500)->required(),
            'group_ids' => $schema->array()->items($schema->integer())->description('Groups to put every listed contact in (see list_contact_groups).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $this->context();

            $body = $this->dashboard(ContactController::class, 'import', [
                'contacts' => $request->get('contacts'),
                'group_ids' => $request->get('group_ids', []),
            ]);

            return Response::structured($body['data']);
        });
    }
}
