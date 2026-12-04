<?php

namespace App\Http\Controllers;

use App\Mcp\ToolException;
use App\Models\Upload;
use App\Services\UploadStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The browser half of create_upload: an AI assistant in ChatGPT / Claude
 * cannot hand file bytes to an MCP tool, so it gives the person this link.
 * The 48-char token is the capability (no sign-in), it works once, for
 * UPLOAD_WINDOW_MINUTES, and only for that one pending upload.
 */
class UploadPageController extends Controller
{
    public function __construct(protected UploadStorage $uploads) {}

    public function show(string $token): View|Response
    {
        $upload = $this->find($token);

        if (! $upload) {
            return response()->view('uploads.expired', [], 404);
        }

        return view('uploads.form', ['upload' => $upload, 'maxMb' => UploadStorage::MAX_BYTES / 1024 / 1024]);
    }

    public function store(Request $request, string $token): View|Response
    {
        $upload = $this->find($token);

        if (! $upload) {
            return response()->view('uploads.expired', [], 404);
        }

        try {
            $upload = $this->receive($request, $upload);
        } catch (ToolException $e) {
            return response()->view('uploads.form', [
                'upload' => $upload->exists ? $upload : null,
                'maxMb' => UploadStorage::MAX_BYTES / 1024 / 1024,
                'error' => $e->getMessage(),
            ], 422);
        }

        return view('uploads.done', ['upload' => $upload]);
    }

    /**
     * The same upload from the in-chat upload box (show_upload_box, an MCP
     * App iframe on the host's sandbox origin). JSON, no session or CSRF: it
     * is a cross-origin multipart POST and the token is the capability, as on
     * the page above. CORS for this path is in config/cors.php.
     */
    public function direct(Request $request, string $token): JsonResponse
    {
        $upload = $this->find($token);

        if (! $upload) {
            return response()->json(['error' => 'This upload link has expired or was already used. Start a new upload.'], 404);
        }

        try {
            $upload = $this->receive($request, $upload);
        } catch (ToolException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($this->uploads->present($upload));
    }

    /** @throws ToolException */
    protected function receive(Request $request, Upload $upload): Upload
    {
        $maxKb = (int) (UploadStorage::MAX_BYTES / 1024);
        $validator = validator($request->all(), ['file' => ['required', 'file', "max:{$maxKb}"]]);
        if ($validator->fails()) {
            throw new ToolException($validator->errors()->first());
        }

        $file = $request->file('file');

        // The name the person picked wins over the one the assistant guessed.
        $name = $this->uploads->cleanFilename($file->getClientOriginalName() ?: $upload->filename);
        $upload->forceFill(['filename' => $name, 'source' => 'browser'])->save();
        $upload = $this->uploads->putBytes($upload, (string) file_get_contents($file->getRealPath()));

        // Single use.
        $upload->forceFill(['token_expires_at' => now()])->save();

        return $upload;
    }

    protected function find(string $token): ?Upload
    {
        return Upload::where('token', $token)
            ->where('status', 'pending')
            ->where('token_expires_at', '>', now())
            ->first();
    }
}
