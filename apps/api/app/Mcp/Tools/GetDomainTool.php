<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Services\DomainManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Get one domain with the exact DNS records the user must add at their DNS provider (DKIM CNAMEs, sender-branding MX + TXT) and the status of each.')]
class GetDomainTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'get_domain';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'domain_id' => $schema->integer()->description('Domain id from list_domains.')->required(),
        ];
    }

    public function handle(Request $request, DomainManager $domains): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request, $domains) {
            $request->validate(['domain_id' => ['required', 'integer']]);
            $domain = $this->context()->account->domains()->findOrFail($request->get('domain_id'));

            return Response::structured($domains->present($domain));
        });
    }
}
