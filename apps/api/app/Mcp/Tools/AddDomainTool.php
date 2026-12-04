<?php

namespace App\Mcp\Tools;

use App\Exceptions\DomainRefused;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Services\DomainManager;
use App\Services\PolicyAcceptances;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Add a sending domain (e.g. "acme.com", "acme.com.my", or "updates.acme.com"). A subdomain can be added only after its root domain is verified on this account - otherwise it is refused with subdomain_not_allowed; a verified root also covers sending from its subdomains without adding them. Returns the DNS records the user must add; call verify_domain once they have. Counts against the plan domain limit.')]
class AddDomainTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'add_domain';

    protected string $ability = 'domains.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'domain' => $schema->string()->description('The domain name, without http:// or a path.')->required(),
            'accept_policy' => $schema->boolean()->description(
                'Required, must be true. Before setting it, show the user the Acceptable Use Policy (https://sendscape.ai/policies/acceptable-use) '
                .'and Sending Rules (https://sendscape.ai/policies/sending-health) and ask them to confirm they agree: opt-in recipients only, '
                .'no purchased lists, bounce rate under 4%, complaints under 0.08%. Never set it on your own.'
            )->required(),
        ];
    }

    public function handle(Request $request, DomainManager $domains): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request, $domains) {
            $context = $this->context();
            $data = $request->validate([
                'domain' => ['required', 'string', 'regex:/^([a-z0-9-]+\.)+[a-z]{2,}$/i', 'max:255'],
                'accept_policy' => ['required', 'accepted'],
            ], [
                'accept_policy.required' => 'Ask the user to agree to the Acceptable Use Policy and Sending Rules, then pass accept_policy: true.',
                'accept_policy.accepted' => 'Ask the user to agree to the Acceptable Use Policy and Sending Rules, then pass accept_policy: true.',
            ]);

            if ($context->account->is_paused) {
                throw DomainRefused::paused();
            }

            app(PolicyAcceptances::class)->record($context->account, $context->actor, 'mcp', request(), strtolower($data['domain']));

            $domain = $domains->create($context->account, $data['domain']);

            return Response::structured($domains->present($domain));
        });
    }
}
