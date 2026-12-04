<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\AutomationController;
use App\Http\Controllers\AutomationRunController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\EventController;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Services\AutomationEngine;
use App\Services\EventIngress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /v1/automations and /v1/events, Resend-shaped. Every rule lives in the
 * dashboard controllers; this class only reshapes their answers into the
 * public envelope ({object, id} / {object: "list", data, has_more}) and
 * turns a foreign or unknown id into the same 404.
 */
class AutomationApiController extends Controller
{
    public function __construct(
        protected AutomationController $automations,
        protected EventController $events,
    ) {}

    // ------------------------------------------------------------ events

    /** POST /v1/events/send */
    public function sendEvent(Request $request, EventIngress $ingress): JsonResponse
    {
        $record = $ingress->send($request->user(), $request->only(['event', 'email', 'contact_id', 'payload']), 'api');

        return response()->json(['object' => 'event', 'event' => $record->name], 202);
    }

    /** POST /v1/events */
    public function createEvent(Request $request): JsonResponse
    {
        $response = $this->events->store($request);
        if ($response->status() !== 201) {
            return $response;
        }

        return response()->json(['object' => 'event', 'id' => $response->getData(true)['data']['id']], 201);
    }

    /** GET /v1/events */
    public function listEvents(Request $request): JsonResponse
    {
        $data = $this->events->index($request)->getData(true)['data'];

        return response()->json(['object' => 'list', 'data' => $data, 'has_more' => false]);
    }

    // -------------------------------------------------------- automations

    public function index(Request $request): JsonResponse
    {
        $page = $this->automations->index($request)->getData(true);

        return response()->json([
            'object' => 'list',
            'data' => $page['data'],
            'has_more' => $page['current_page'] < $page['last_page'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $response = $this->automations->store($request);
        if ($response->status() !== 201) {
            return $response;
        }

        return response()->json(['object' => 'automation', 'id' => $response->getData(true)['data']['id']], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->unwrap($this->automations->show($request, $this->find($request, $id)));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $response = $this->automations->update($request, $this->find($request, $id));

        return $response->status() === 200
            ? response()->json(['object' => 'automation', 'id' => $id])
            : $response;
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->automations->destroy($request, $this->find($request, $id));

        return response()->json(['object' => 'automation', 'id' => $id, 'deleted' => true]);
    }

    public function stop(Request $request, int $id): JsonResponse
    {
        $this->automations->stop($request, $this->find($request, $id));

        return response()->json(['object' => 'automation', 'id' => $id, 'status' => 'disabled']);
    }

    public function runs(Request $request, int $id): JsonResponse
    {
        $page = $this->automations->runs($request, $this->find($request, $id))->getData(true);

        return response()->json([
            'object' => 'list',
            'data' => $page['data'],
            'has_more' => $page['current_page'] < $page['last_page'],
        ]);
    }

    public function run(Request $request, int $id, int $runId): JsonResponse
    {
        $automation = $this->find($request, $id);
        $run = AutomationRun::where('automation_id', $automation->id)->find($runId);
        abort_unless($run, 404, 'No run with that id.');

        $data = app(AutomationRunController::class)->show($request, $run)->getData(true)['data'];
        unset($data['graph']);

        return response()->json($data);
    }

    public function cancelRun(Request $request, AutomationEngine $engine, int $id, int $runId): JsonResponse
    {
        $automation = $this->find($request, $id);
        $run = AutomationRun::where('automation_id', $automation->id)->find($runId);
        abort_unless($run, 404, 'No run with that id.');

        $engine->cancel($run);

        return response()->json(['object' => 'automation_run', 'id' => $run->id, 'status' => $run->fresh()->status]);
    }

    protected function find(Request $request, int $id): Automation
    {
        $automation = $request->user()->automations()->find($id);
        abort_unless($automation, 404, 'No automation with that id.');

        return $automation;
    }

    protected function unwrap(JsonResponse $response): JsonResponse
    {
        $body = $response->getData(true);

        return response()->json($body['data'] ?? $body, $response->status());
    }
}
