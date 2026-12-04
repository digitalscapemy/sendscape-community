<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\SendRejected;
use App\Http\Controllers\Concerns\ServesInboundAttachments;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\InboundEmail;
use App\Support\InboundQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /v1/emails/receiving[/{id}[/attachments/{index}]]. Full-access keys
 * only (like the send-log reads). A key bound to one domain sees only the
 * mail received on that domain; anything else is a 404, never a 403.
 */
class ReceivedEmailController extends Controller
{
    use ServesInboundAttachments;

    public function index(Request $request): JsonResponse
    {
        $q = $request->validate(InboundQuery::rules());

        try {
            return response()->json(InboundQuery::page($request->user(), $q, $this->keyDomainId($request)));
        } catch (SendRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->find($request, $id)->presentPublic(withUrls: true));
    }

    public function attachment(Request $request, int $id, int $index): Response
    {
        return $this->attachmentResponse($this->find($request, $id), $index);
    }

    protected function find(Request $request, int $id): InboundEmail
    {
        $email = $request->user()->inboundEmails()
            ->when($this->keyDomainId($request), fn ($q, $domainId) => $q->where('domain_id', $domainId))
            ->find($id);

        abort_unless($email, 404, 'No received email with that id.');

        return $email;
    }

    protected function keyDomainId(Request $request): ?int
    {
        $key = $request->attributes->get('api_key');

        return $key instanceof ApiKey ? $key->domain_id : null;
    }
}
