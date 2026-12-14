<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Get one sent email by id: recipients, subject, delivery status and its event timeline (delivered, bounced, opened...).')]
class GetEmailTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'get_email';

    protected string $ability = 'emails.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Email id from send_email or list_emails.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $request->validate(['id' => ['required', 'integer']]);

            // A domain-bound key reads only its own domain's mail.
            $log = $context->account->sendLogs()
                ->when($context->boundDomainId(), fn ($q, $domainId) => $q->where('domain_id', $domainId))
                ->findOrFail($request->get('id'));

            return Response::structured($log->presentPublic());
        });
    }
}
