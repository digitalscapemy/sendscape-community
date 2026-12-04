<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Services\AccountStats;
use App\Services\UploadStorage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Account health at a glance: sending quota today and this month (used / limit), bounce and complaint rates against the safe limits (hard bounces 4% / complaints 0.08%; over them opens a review, automatic pause only above 5% / 0.1%), whether sending is paused, plans, contact count, attachment upload space used / limit, and the latest sends. Start here for "how is my account doing?".')]
class GetAccountOverviewTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'get_account_overview';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, AccountStats $stats, UploadStorage $uploads): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($stats, $uploads) {
            $context = $this->context();
            $account = $context->account;

            $overview = $stats->overview($account);

            return Response::structured([
                'account' => [
                    'name' => $account->name,
                    'plan' => $account->plan,
                    'marketing_plan' => $account->marketing_plan,
                    // The dashboard's `account` block is the pause state.
                    ...$overview['account'],
                ],
                'connected_as' => $context->apiKey ? 'api_key' : $context->role,
                'contacts' => ['count' => $account->contacts()->count(), 'limit' => $account->contact_limit],
                // Attachment upload space (create_upload / show_upload_box).
                'storage' => $uploads->forTool($account),
                ...array_diff_key($overview, ['account' => true]),
            ]);
        });
    }
}
