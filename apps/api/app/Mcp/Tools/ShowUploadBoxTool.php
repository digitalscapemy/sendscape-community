<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\Resources\UploadBoxApp;
use App\Services\UploadStorage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[RendersApp(resource: UploadBoxApp::class)]
#[Description('Show an upload box inside the chat so the user can drop a file they want to ATTACH to an email straight from their device - the way to get a file they attached in Claude (or any chat that cannot pass files to tools) onto Sendscape without leaving the chat. Uploads are email attachments only, not file storage: deleted 7 days after upload, at most 100 MB held per account. Call it, then ask the user to drop the file into the box. When they do, the box posts a message with each upload_id; use attachments[].upload_id in send_email (add content_id and <img src="cid:ID"> to show an image inside the body). If no message arrives, call get_upload without an upload_id to see the latest uploads. If the user says no box appeared, their app does not show interactive boxes: use create_upload and give them browser_upload_url instead. In ChatGPT, prefer send_email.files / upload_from_url.file for a file already attached.')]
class ShowUploadBoxTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'show_upload_box';

    protected string $ability = 'emails.send';

    public function __construct(protected UploadStorage $uploads) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'multiple' => $schema->boolean()->description('Allow several files at once (default true).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $data = $request->validate([
                'multiple' => ['nullable', 'boolean'],
            ]);

            return Response::structured([
                'max_mb' => (int) (UploadStorage::MAX_BYTES / 1024 / 1024),
                'storage' => $this->uploads->forTool($context->account),
                'next' => 'An upload box is showing in the chat. Ask the user to drop the file into it, then wait for the message with the upload_id.',
            ]);
        });
    }
}
