<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Services\UploadStorage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Start an upload of a file the user wants to ATTACH to an email they are sending now (e.g. one attached in this chat). Uploads are email attachments only, not file storage: deleted 7 days after upload, at most 100 MB held per account. Returns upload_id, put_url and browser_upload_url. If you can run shell commands and can see the file, PUT its bytes to put_url with the returned headers (curl -X PUT --data-binary @file). Otherwise give the user browser_upload_url to open and pick the file, and wait for them to say it is done. Then call get_upload: when status is "ready", use attachments[].upload_id in send_email (add content_id and <img src="cid:ID"> to show an image inside the body). Max 10 MB.')]
class CreateUploadTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'create_upload';

    protected string $ability = 'emails.send';

    public function __construct(protected UploadStorage $uploads) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'filename' => $schema->string()->description('File name, e.g. "invoice.pdf" or "banner.png".')->required(),
            'content_type' => $schema->string()->description('Media type, e.g. "application/pdf". Must match the Content-Type header of the PUT.'),
            'size' => $schema->integer()->description('Size in bytes, if known.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $data = $request->validate([
                'filename' => ['required', 'string', 'max:255'],
                'content_type' => ['nullable', 'string', 'max:78'],
                'size' => ['nullable', 'integer', 'min:1'],
            ]);

            $upload = $this->uploads->create($context->account, $data['filename'], $data['content_type'] ?? null, $data['size'] ?? null);
            $put = $this->uploads->presignPut($upload);

            return Response::structured([
                'upload_id' => $upload->id,
                'put_url' => $put['url'] ?? null,
                'put_headers' => $put['headers'] ?? null,
                'browser_upload_url' => $upload->browserUploadUrl(),
                'direct_upload_url' => $upload->directUploadUrl(),
                'upload_window_expires_at' => $upload->token_expires_at->toIso8601String(),
                'storage' => $this->uploads->forTool($context->account),
                'next' => 'Upload the bytes (PUT to put_url, or the user opens browser_upload_url), then call get_upload with this upload_id.',
            ]);
        });
    }
}
