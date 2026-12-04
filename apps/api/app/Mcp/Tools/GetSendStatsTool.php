<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Services\AccountStats;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Daily send counts by status (delivered, bounced, complained, failed...) with period totals, delivery/bounce/complaint rates, and the previous period for comparison. Use range 7/14/30/all, or from/to dates; optionally one domain.')]
class GetSendStatsTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'get_send_stats';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'range' => $schema->string()->enum(['7', '14', '30', 'all'])->description('Last N days (default 7) or all time.'),
            'from' => $schema->string()->description('Start date YYYY-MM-DD (instead of range).'),
            'to' => $schema->string()->description('End date YYYY-MM-DD.'),
            'domain_id' => $schema->integer()->description('Only sends from this domain.'),
        ];
    }

    public function handle(Request $request, AccountStats $stats): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request, $stats) {
            $context = $this->context();
            $validated = $request->validate(AccountStats::sendsRules());

            return Response::structured($stats->sends($context->account, $validated));
        });
    }
}
