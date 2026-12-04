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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Re-check a domain DNS records now and return its updated status. DNS changes can take minutes to hours to propagate; Sendscape also re-checks automatically.')]
class VerifyDomainTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'verify_domain';

    protected string $ability = 'domains.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'domain_id' => $schema->integer()->description('Domain id from list_domains.')->required(),
        ];
    }

    public function handle(Request $request, DomainManager $domains): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request, $domains) {
            $context = $this->context();
            $request->validate(['domain_id' => ['required', 'integer']]);
            $domain = $context->account->domains()->findOrFail($request->get('domain_id'));

            return Response::structured($domains->present($domains->verify($domain, $context->account)));
        });
    }
}
