<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\SendRejected;
use App\Http\Controllers\Api\Concerns\EnforcesKeyDomain;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Services\SendCore;
use App\Support\EmailPayload;
use App\Support\EmailQuery;
use App\Support\SendChannel;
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
            $log = $this->core->send($request->user(), $data, channel: SendChannel::forApiRequest($request));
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
        // A domain-bound key reads only its own domain's mail; another
        // domain's email is the same 404 as a foreign one.
        $log = $request->user()->sendLogs()
            ->when($this->keyDomainId($request), fn ($q, $domainId) => $q->where('domain_id', $domainId))
            ->find($id);

        abort_unless($log, 404, 'No email with that id.');

        return response()->json($log->presentPublic());
    }

    /** GET /v1/emails - see EmailQuery (shared with the MCP list_emails tool). */
    public function index(Request $request): JsonResponse
    {
        $q = $request->validate(EmailQuery::rules());

        try {
            return response()->json(EmailQuery::page($request->user(), $q, $this->keyDomainId($request)));
        } catch (SendRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }
    }

    /** The domain a bound API key is confined to, null for an unbound key. */
    protected function keyDomainId(Request $request): ?int
    {
        $key = $request->attributes->get('api_key');

        return $key instanceof ApiKey ? $key->domain_id : null;
    }
}
