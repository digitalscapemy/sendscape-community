<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\ToolException;
use App\Services\EmailBatch;
use App\Support\SendChannel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
#[Description('Send up to 100 separate emails in one call (no attachments). Every message is validated first; if any is invalid nothing is sent. Each message then gets its own result, in order. For one message to a contact list, use a broadcast instead.')]
class SendBatchEmailsTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'send_batch_emails';

    protected string $ability = 'emails.send';

    public function schema(JsonSchema $schema): array
    {
        return [
            'emails' => $schema->array()->items($schema->object([
                'from' => $schema->string()->required(),
                'to' => $schema->array()->items($schema->string())->required(),
                'subject' => $schema->string()->required(),
                'html' => $schema->string(),
                'text' => $schema->string(),
                'reply_to' => $schema->array()->items($schema->string()),
            ]))->max(EmailBatch::MAX_MESSAGES)->description('The messages, same fields as send_email.')->required(),
        ];
    }

    public function handle(Request $request, EmailBatch $batch): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request, $batch) {
            $context = $this->context();

            [$status, $body] = $batch->run($context->account, $context->apiKey, $request->get('emails'), SendChannel::MCP);

            if ($status >= 400) {
                $detail = isset($body['errors']) ? ' '.json_encode($body['errors']) : '';

                throw new ToolException("{$body['error']}: {$body['message']}{$detail}");
            }

            return Response::structured(['results' => $body['data']]);
        });
    }
}
