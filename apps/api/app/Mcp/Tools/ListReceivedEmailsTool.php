<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Support\InboundQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List emails RECEIVED on this account\'s domains (inbound), newest first, without bodies. Filter by domain, recipient, sender, status (received or dropped) or date. Use get_received_email for the body. Page with next_cursor.')]
class ListReceivedEmailsTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'list_received_emails';

    protected string $ability = 'inbound.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(100)->description('Default 20.'),
            'cursor' => $schema->string()->description('next_cursor from the previous page.'),
            'domain' => $schema->string()->description('Only mail received on this domain, e.g. acme.com.'),
            'status' => $schema->string()->enum(['received', 'dropped']),
            'to' => $schema->string()->description('Exact recipient address.'),
            'from' => $schema->string()->description('Exact sender address.'),
            'search' => $schema->string()->description('Text in the subject, sender or recipient.'),
            'since' => $schema->string()->description('ISO date or datetime.'),
            'until' => $schema->string()->description('ISO date (whole day) or datetime.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $q = $request->validate(InboundQuery::rules());

            return Response::structured(InboundQuery::page($context->account, $q, $context->boundDomainId()));
        });
    }
}
