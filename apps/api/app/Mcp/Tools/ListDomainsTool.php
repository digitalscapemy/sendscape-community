<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Models\Domain;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the account sending domains and whether each can send. Only addresses on a domain with sending_enabled=true can be used as `from`.')]
class ListDomainsTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'list_domains';

    protected string $ability = 'account.read';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () {
            $domains = $this->context()->account->domains()->latest()->get()
                ->map(fn (Domain $d) => [
                    'id' => $d->id,
                    'domain' => $d->domain,
                    'verification_status' => $d->verification_status,
                    'sending_enabled' => (bool) $d->sending_enabled,
                    'mail_from_status' => $d->mail_from_status,
                    'verified_at' => $d->verified_at?->toIso8601String(),
                ])->values()->all();

            return Response::structured(['domains' => $domains]);
        });
    }
}
