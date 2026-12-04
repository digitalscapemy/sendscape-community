<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\ContactController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\Concerns\RequiresConfirmation;
use App\Models\Contact;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[Description('Permanently delete a contact (by id or email). Two steps: call without confirm for a preview, ask the user, then call again with confirm=true. An unsubscribed address stays opted out even if re-added later. To stop mailing someone, prefer update_contact with subscribed=false.')]
class DeleteContactTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors, RequiresConfirmation;

    protected string $name = 'delete_contact';

    protected string $ability = 'contacts.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer(),
            'email' => $schema->string(),
            'confirm' => $schema->boolean()->description('Leave out first to get a preview; pass true only after the user agreed.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $contacts = $this->context()->account->contacts();
            $contact = $request->get('contact_id')
                ? $contacts->findOrFail((int) $request->get('contact_id'))
                : $contacts->where('email', Contact::normalizeEmail((string) $request->get('email')))->firstOrFail();

            if (! $this->confirmed($request)) {
                return $this->needsConfirmation("Delete the contact {$contact->email}. This cannot be undone.", $contact->load('groups')->present());
            }

            $this->dashboard(ContactController::class, 'destroy', [], ['contact' => $contact], 'DELETE');

            return Response::text("Deleted contact {$contact->email}.");
        });
    }
}
