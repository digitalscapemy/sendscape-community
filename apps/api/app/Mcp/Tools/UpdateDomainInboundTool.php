<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Services\DomainManager;
use App\Services\InboundDomains;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Turn receiving (inbound email) on or off for ONE domain, or change which addresses it accepts. Receiving needs an MX record on the ROOT domain, which replaces the domain\'s current mailbox provider (e.g. Google Workspace): before enabling, check get_domain inbound.foreign_mx and warn the user. Returns the domain with its inbound.records to add.')]
class UpdateDomainInboundTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'update_domain_inbound';

    protected string $ability = 'domains.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'domain_id' => $schema->integer()->description('Domain id from list_domains.')->required(),
            'enabled' => $schema->boolean()->description('true to start receiving, false to stop.'),
            'mode' => $schema->string()->enum(['catch_all', 'addresses'])->description('catch_all accepts every address on the domain; addresses accepts only the list.'),
            'addresses' => $schema->array()->items($schema->string())->description('Local parts to accept in addresses mode, e.g. ["support", "billing", "*+orders"]. * is a wildcard.'),
        ];
    }

    public function handle(Request $request, InboundDomains $inbound, DomainManager $domains): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request, $inbound, $domains) {
            $context = $this->context();
            $request->validate(['domain_id' => ['required', 'integer'], 'enabled' => ['sometimes', 'boolean']]);

            $domain = $context->account->domains()->findOrFail($request->get('domain_id'));

            if ($request->get('enabled') !== null) {
                $domain = $request->get('enabled')
                    ? ($domain->inbound_enabled ? $domain : $inbound->enable($domain))
                    : ($domain->inbound_enabled ? $inbound->disable($domain) : $domain);
            }

            $settings = array_filter([
                'mode' => $request->get('mode'),
                'addresses' => $request->get('addresses'),
            ], fn ($v) => $v !== null);

            if ($settings !== []) {
                $domain = $inbound->updateSettings($domain, $context->account, $settings);
            }

            return Response::structured($domains->present($domain));
        });
    }
}
