<?php

namespace App\Mcp\Resources;

use App\Services\UploadStorage;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Ui\AppMeta;
use Laravel\Mcp\Server\Ui\Csp;

/**
 * The in-chat upload box (MCP Apps, ui://upload-box) that show_upload_box
 * renders. claude.ai and ChatGPT never hand a chat attachment's bytes to a
 * tool, so the person drops the file into this box instead: it calls
 * create_upload through the host, POSTs the file to /upload/{token}/direct,
 * confirms with get_upload and tells the assistant the upload_id. The page
 * never leaves the chat.
 */
#[Description('Upload box for files the user wants to attach to an email.')]
class UploadBoxApp extends AppResource
{
    protected string $uri = 'ui://sendscape/upload-box';

    protected string $name = 'upload-box';

    protected string $title = 'Attach a file to your email';

    public function handle(Request $request): Response
    {
        return Response::view('mcp.upload-box', [
            'title' => $this->title(),
            'maxMb' => (int) (UploadStorage::MAX_BYTES / 1024 / 1024),
        ]);
    }

    /** The box only talks to our own API host. */
    public function appMeta(): AppMeta
    {
        $origin = rtrim((string) config('app.url'), '/');

        return AppMeta::make()
            ->csp(Csp::make()->connectDomains([$origin]))
            ->prefersBorder(true);
    }

    /**
     * No `domain`: the package would default it to APP_URL's host, but hosts
     * give it a host-specific meaning (claude.ai expects its own sandbox
     * subdomain format) and the box needs no stable origin - CORS on
     * /upload/{token}/direct is a wildcard.
     */
    public function resolvedAppMeta(): array
    {
        return $this->appMeta()->toArray();
    }
}
