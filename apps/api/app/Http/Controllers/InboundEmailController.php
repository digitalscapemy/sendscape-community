<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Concerns\ServesInboundAttachments;
use App\Models\InboundEmail;
use App\Support\InboundQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard's Received page. Same filters as GET /v1/emails/receiving
 * (InboundQuery), but page-numbered like the send log.
 */
class InboundEmailController extends Controller
{
    use PerPage, ServesInboundAttachments;

    public function index(Request $request): JsonResponse
    {
        $q = $request->validate(InboundQuery::rules());

        $page = InboundQuery::query($request->account(), $q)
            ->orderByDesc('id')
            ->paginate($this->perPage($request, 50));

        $page->setCollection($page->getCollection()->map->presentSummary());

        return response()->json($page);
    }

    public function show(Request $request, InboundEmail $inboundEmail): JsonResponse
    {
        $this->authorizeEmail($request, $inboundEmail);

        // Download links (.eml + attachments) are presigned R2 URLs the
        // browser opens directly - nothing is proxied through this server.
        return response()->json(['data' => $inboundEmail->presentPublic(withUrls: true)]);
    }

    public function attachment(Request $request, InboundEmail $inboundEmail, int $index): Response
    {
        $this->authorizeEmail($request, $inboundEmail);

        return $this->attachmentResponse($inboundEmail, $index);
    }

    protected function authorizeEmail(Request $request, InboundEmail $email): void
    {
        abort_unless($email->user_id === $request->account()->id, 404);
    }
}
