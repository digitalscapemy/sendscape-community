<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\ToolException;
use App\Models\Upload;
use App\Services\UploadStorage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Check an upload from create_upload, upload_from_url or the show_upload_box box. status "pending" = the file has not arrived yet (ask the user to finish the upload). status "ready" = use attachments[].upload_id in send_email. Without upload_id it lists the account\'s uploads from the last hour, newest first - use that when the user says they uploaded something in the box but you have no upload_id.')]
class GetUploadTool extends Tool
{
    use ActsForAccount, HandlesToolErrors;

    /** How many recent uploads the id-less form returns. */
    public const RECENT_LIMIT = 10;

    protected string $name = 'get_upload';

    protected string $ability = 'emails.send';

    public function __construct(protected UploadStorage $uploads) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'upload_id' => $schema->string()->description('The upload_id. Omit to list uploads from the last hour.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $request->validate(['upload_id' => ['nullable', 'string', 'max:40']]);

            if (! $request->get('upload_id')) {
                $recent = Upload::where('user_id', $context->account->id)
                    ->where('created_at', '>=', now()->subHour())
                    ->latest('created_at')->latest('id')
                    ->limit(self::RECENT_LIMIT)
                    ->get()
                    ->map(function (Upload $u) {
                        // One refused file must not hide the rest of the list.
                        try {
                            $u = $this->uploads->finalize($u);
                        } catch (ToolException) {
                            $u = $u->fresh() ?? $u;
                        }

                        return $this->uploads->present($u);
                    })
                    ->values()
                    ->all();

                return Response::structured(['uploads' => $recent]);
            }

            $upload = Upload::where('user_id', $context->account->id)->findOrFail($request->get('upload_id'));
            $upload = $this->uploads->finalize($upload);

            return Response::structured($this->uploads->present($upload));
        });
    }
}
