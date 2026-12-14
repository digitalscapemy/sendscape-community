<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Support\EmailQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List sent emails, newest first, with their delivery status (accepted, delayed, delivered, bounced, complained, failed, rejected). Filter by status, recipient, sender, tag or date. Page with next_cursor.')]
class ListEmailsTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'list_emails';

    protected string $ability = 'emails.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(100)->description('Default 20.'),
            'cursor' => $schema->string()->description('next_cursor from the previous page.'),
            'status' => $schema->string()->enum(['queued', 'accepted', 'delayed', 'delivered', 'bounced', 'complained', 'failed', 'rejected']),
            'to' => $schema->string()->description('Exact recipient address.'),
            'from' => $schema->string()->description('Exact sender address.'),
            'tag' => $schema->string()->description('name or name:value.'),
            'since' => $schema->string()->description('ISO date or datetime.'),
            'until' => $schema->string()->description('ISO date (whole day) or datetime.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $q = $request->validate(EmailQuery::rules());

            return Response::structured(EmailQuery::page($context->account, $q, $context->boundDomainId()));
        });
    }
}
