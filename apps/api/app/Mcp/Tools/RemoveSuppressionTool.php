<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\SuppressionController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\Concerns\RequiresConfirmation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[Description('Remove an address from the suppression list so it can be emailed again. Two steps (confirm). Removing a hard bounce or a spam complaint risks the account reputation - only do it when the user is sure the address is good and wants mail.')]
class RemoveSuppressionTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors, RequiresConfirmation;

    protected string $name = 'remove_suppression';

    protected string $ability = 'suppressions.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'address' => $schema->string()->description('The suppressed address (or use suppression_id).'),
            'suppression_id' => $schema->integer(),
            'confirm' => $schema->boolean()->description('Leave out first to get a preview; pass true only after the user agreed.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $suppressions = $this->context()->account->suppressions();
            $suppression = $request->get('suppression_id')
                ? $suppressions->findOrFail((int) $request->get('suppression_id'))
                : $suppressions->where('address', strtolower((string) $request->get('address')))->firstOrFail();

            if (! $this->confirmed($request)) {
                $risk = in_array($suppression->reason, ['bounce', 'complaint'], true)
                    ? " It was suppressed because of a {$suppression->reason} - emailing it again can hurt the account reputation."
                    : '';

                return $this->needsConfirmation("Allow email to {$suppression->address} again.{$risk}", $suppression->presentPublic());
            }

            $this->dashboard(SuppressionController::class, 'destroy', [], ['suppression' => $suppression], 'DELETE');

            return Response::text("{$suppression->address} is no longer suppressed.");
        });
    }
}
