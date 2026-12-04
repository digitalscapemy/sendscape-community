<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\ToolException;
use App\Services\UploadStorage;
use App\Support\AttachmentFetcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
#[Description('Upload a file to attach to an email from a link: either `file` (a file the user attached in ChatGPT) or `url` (a direct public https URL). Returns an upload_id for send_email attachments[].upload_id. Uploads are email attachments only, not file storage: deleted 7 days after upload, at most 100 MB held per account. A file at a public URL can also go straight into send_email attachments[].path without uploading. Max 10 MB.')]
class UploadFromUrlTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    protected string $name = 'upload_from_url';

    protected string $ability = 'emails.send';

    public function __construct(protected UploadStorage $uploads, protected AttachmentFetcher $fetcher)
    {
        // ChatGPT fills `file` with {download_url, file_id} for a file attached in the chat.
        $this->setMeta('openai/fileParams', ['file']);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'file' => $schema->object([
                'download_url' => $schema->string(),
                'file_id' => $schema->string(),
            ])->description('A file attached in the chat (ChatGPT fills this in).'),
            'url' => $schema->string()->description('Public https URL of the file, when there is no attached file.'),
            'filename' => $schema->string()->description('File name, e.g. "invoice.pdf". Taken from the URL when omitted.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $data = $request->validate([
                'file' => ['nullable', 'array'],
                'file.download_url' => ['nullable', 'string', 'max:4096'],
                'url' => ['nullable', 'string', 'max:2048'],
                'filename' => ['nullable', 'string', 'max:255'],
            ]);

            $url = $data['file']['download_url'] ?? $data['url'] ?? null;
            if (! $url) {
                throw new ToolException('Give `file` (an attached file) or `url` (a public https URL).');
            }

            $filename = $data['filename'] ?? (basename((string) parse_url($url, PHP_URL_PATH)) ?: 'file');
            $upload = $this->uploads->create($context->account, $filename, source: 'url');

            try {
                [$bytes, $type] = $this->fetcher->download($url, $upload->filename, $context->account->id);
                if ($type && ! $upload->content_type) {
                    $upload->content_type = $type;
                }
                $upload = $this->uploads->putBytes($upload, $bytes);
            } catch (\Throwable $e) {
                if ($upload->exists) {
                    $this->uploads->discard($upload);
                }
                throw $e;
            }

            return Response::structured($this->uploads->present($upload));
        });
    }
}
