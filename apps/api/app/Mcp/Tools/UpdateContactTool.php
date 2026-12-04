<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\ContactController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Models\Contact;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Update one contact by id or email: name, custom properties (replaces the whole map), group membership (replaces the list), or subscription. Set subscribed=false to unsubscribe. Only resubscribe someone who has asked for it - they opted out themselves.')]
class UpdateContactTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'update_contact';

    protected string $ability = 'contacts.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->description('Contact id, or use email.'),
            'email' => $schema->string()->description('Contact email, if you do not have the id.'),
            'first_name' => $schema->string(),
            'last_name' => $schema->string(),
            'properties' => $schema->object()->description('Replaces all custom properties; {} clears them.'),
            'group_ids' => $schema->array()->items($schema->integer())->description('Replaces the contact groups.'),
            'subscribed' => $schema->boolean(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $contact = $this->findContact($request);

            $input = array_intersect_key($request->all(), array_flip(['first_name', 'last_name', 'properties', 'group_ids', 'subscribed']));
            $body = $this->dashboard(ContactController::class, 'update', $input, ['contact' => $contact], 'PATCH');

            return Response::structured($body['data']);
        });
    }

    private function findContact(Request $request): Contact
    {
        $contacts = $this->context()->account->contacts();

        if ($request->get('contact_id')) {
            return $contacts->findOrFail((int) $request->get('contact_id'));
        }

        $request->validate(['email' => ['required', 'email']]);

        return $contacts->where('email', Contact::normalizeEmail($request->get('email')))->firstOrFail();
    }
}
