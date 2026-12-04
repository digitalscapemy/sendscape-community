<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\SendRejected;
use App\Http\Controllers\Api\Concerns\EnforcesKeyDomain;
use App\Http\Controllers\Controller;
use App\Services\SendCore;
use App\Support\EmailPayload;
use App\Support\EmailQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailController extends Controller
{
    use EnforcesKeyDomain;

    public function __construct(protected SendCore $core) {}

    /**
     * POST /v1/emails - the public send endpoint (Resend-shaped).
     *
     * Shape is EmailPayload's (shared with the batch endpoint); every
     * semantic rail is SendCore's. Validation failures are Laravel's standard
     * 422; everything with a machine code is the {error, message} envelope.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $data = EmailPayload::validate($request->all());
            $this->assertKeyMaySendFrom($request->attributes->get('api_key'), $request->user(), $data['from']);
            $log = $this->core->send($request->user(), $data, channel: 'api');
        } catch (SendRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }

        // Lets the idempotency store link a replayable response to its row.
        $request->attributes->set('idempotency.send_log_id', $log->id);

        return response()->json([
            'id' => $log->id,
            'message_id' => $log->ses_message_id,
            'status' => $log->status,
        ], 202);
    }

    /**
     * GET /v1/emails/{id}. A foreign id is a 404 like an unknown one - the
     * integer ids are sequential across tenants, so a 403 would confirm that
     * someone else's email exists.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $log = $request->user()->sendLogs()->find($id);

        abort_unless($log, 404, 'No email with that id.');

        return response()->json($log->presentPublic());
    }

    /** GET /v1/emails - see EmailQuery (shared with the MCP list_emails tool). */
    public function index(Request $request): JsonResponse
    {
        $q = $request->validate(EmailQuery::rules());

        try {
            return response()->json(EmailQuery::page($request->user(), $q));
        } catch (SendRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }
    }
}
