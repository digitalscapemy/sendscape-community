<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Api\Concerns\EnforcesKeyDomain;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Services\SendCore;
use App\Support\EmailPayload;
use App\Support\SendChannel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
#[Description('Send one email through Sendscape (the same pipeline as POST /v1/emails). The `from` address must be on a verified domain of this account - call list_domains first. For a test that reaches no real inbox, send to delivered@sandbox.sendscape.ai (also bounced@ / complained@ / suppressed@ to simulate those). Files the user attached in this chat: in ChatGPT pass them in `files`; in Claude and other chats call show_upload_box so the user drops them into the chat, then use attachments[].upload_id. Images in the body: attach the image (upload_id, path or content) with content_id and use <img src="cid:ID">, or <img src> with an image already hosted publicly elsewhere (Google Drive share links do not render). Returns the email id; check delivery later with get_email.')]
class SendEmailTool extends Tool
{
    use ActsForAccount, EnforcesKeyDomain, HandlesToolErrors;

    protected string $name = 'send_email';

    protected string $ability = 'emails.send';

    public function __construct(protected SendCore $core)
    {
        // ChatGPT fills `files` with {download_url, file_id} for files attached in the chat.
        $this->setMeta('openai/fileParams', ['files']);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('Sender, e.g. "Acme <hello@acme.com>". Must be on a verified domain.')->required(),
            'to' => $schema->array()->items($schema->string())->description('Recipient addresses (to + cc + bcc max 50).')->required(),
            'subject' => $schema->string()->description('Subject line.')->required(),
            'html' => $schema->string()->description('HTML body. Provide html, text, or both.'),
            'text' => $schema->string()->description('Plain-text body.'),
            'cc' => $schema->array()->items($schema->string()),
            'bcc' => $schema->array()->items($schema->string()),
            'reply_to' => $schema->array()->items($schema->string())->description('Reply-To addresses.'),
            'tags' => $schema->array()->items($schema->object([
                'name' => $schema->string()->required(),
                'value' => $schema->string()->required(),
            ]))->description('Tags for filtering later (letters, digits, _ and - only).'),
            'headers' => $schema->object()->description('Extra headers as {"Name": "value"}.'),
            'attachments' => $schema->array()->items($schema->object([
                'filename' => $schema->string()->description('Name the recipient sees, e.g. "invoice.pdf".')->required(),
                'upload_id' => $schema->string()->description('A ready upload from create_upload / upload_from_url / show_upload_box. Give ONE of upload_id, path or content.'),
                'path' => $schema->string()->description('Public https URL of the file. Sendscape downloads it once at send time and does not store it.'),
                'content' => $schema->string()->description('Base64-encoded file content. Only for tiny files.'),
                'content_type' => $schema->string()->description('Media type, e.g. "application/pdf". Taken from the download when omitted.'),
                'content_id' => $schema->string()->description('Makes the file an inline image: reference it in html as <img src="cid:THIS_ID">.'),
            ]))->description('Optional attachments: up to 10 files, 10 MB total. Executables and scripts are refused.'),
            'files' => $schema->array()->items($schema->object([
                'download_url' => $schema->string(),
                'file_id' => $schema->string(),
                'filename' => $schema->string(),
            ]))->description('Files attached in the chat (ChatGPT fills this in). Sent as attachments.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();

            $data = EmailPayload::validate($this->withChatFiles($request->all()));
            $this->assertKeyMaySendFrom($context->apiKey, $context->account, $data['from']);
            $log = $this->core->send($context->account, $data, channel: SendChannel::MCP);

            return Response::structured([
                'id' => $log->id,
                'message_id' => $log->ses_message_id,
                'status' => $log->status,
            ]);
        });
    }

    /**
     * ChatGPT `files` -> attachments[].path. The download_url is a short-lived
     * https link, fetched once at send time through the SSRF guard like any path.
     */
    protected function withChatFiles(array $input): array
    {
        $files = $input['files'] ?? null;
        unset($input['files']);

        if (! is_array($files) || $files === []) {
            return $input;
        }

        $attachments = is_array($input['attachments'] ?? null) ? $input['attachments'] : [];
        foreach ($files as $i => $file) {
            if (! is_array($file) || empty($file['download_url'])) {
                continue;
            }
            $name = (string) ($file['filename'] ?? '') ?: basename((string) parse_url((string) $file['download_url'], PHP_URL_PATH));
            $attachments[] = ['filename' => $name !== '' ? $name : 'file-'.($i + 1), 'path' => (string) $file['download_url']];
        }
        $input['attachments'] = $attachments;

        return $input;
    }
}
