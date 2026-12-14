<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EmailBatch;
use App\Support\SendChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /v1/emails/batch - up to 100 messages in one call. The semantics
 * (validate-all-first, per-message results, early abort on account-level
 * verdicts) live in EmailBatch, shared with the MCP send_batch_emails tool.
 */
class EmailBatchController extends Controller
{
    public const MAX_MESSAGES = EmailBatch::MAX_MESSAGES;

    public function store(Request $request, EmailBatch $batch): JsonResponse
    {
        set_time_limit(120);

        [$status, $body] = $batch->run($request->user(), $request->attributes->get('api_key'), $request->json()->all(), SendChannel::forApiRequest($request));

        return response()->json($body, $status);
    }
}
