<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PerPage;
use App\Models\EventDefinition;
use App\Services\EventIngress;
use App\Support\AutomationGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Event definitions (name + optional payload schema) and the received-event
 * log. Defining an event is optional - sending one is what matters - but a
 * definition gives the canvas a picker and the API a 422 on a bad payload.
 */
class EventController extends Controller
{
    use PerPage;

    public const MAX_DEFINITIONS = 200;

    public function index(Request $request): JsonResponse
    {
        $account = $request->account();
        $defined = $account->eventDefinitions()->orderBy('name')->get();

        // Names seen in automations or the log but never defined still show,
        // so the picker offers what is actually in use.
        $used = $account->automations()->whereNotNull('trigger_event')->pluck('trigger_event')
            ->merge($account->contactEvents()->select('name')->distinct()->limit(200)->pluck('name'))
            ->unique()
            ->reject(fn ($n) => str_starts_with($n, EventDefinition::RESERVED_PREFIX) || $defined->contains('name', $n))
            ->values();

        return response()->json([
            'data' => $defined->map->present()->values(),
            'undefined' => $used,
            'built_in' => EventDefinition::BUILT_INS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $request->account();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'schema' => ['nullable', 'array'],
        ]);

        $name = trim($data['name']);
        if ($problem = AutomationGraph::eventNameProblem($name, allowBuiltIn: false)) {
            return response()->json(['message' => $problem, 'errors' => ['name' => [$problem]]], 422);
        }
        if ($account->eventDefinitions()->where('name', $name)->exists()) {
            return response()->json(['message' => 'An event with this name already exists.', 'errors' => ['name' => ['Already exists.']]], 422);
        }
        if ($account->eventDefinitions()->count() >= self::MAX_DEFINITIONS) {
            return response()->json(['message' => 'You have reached the limit of '.self::MAX_DEFINITIONS.' events.'], 422);
        }

        $event = $account->eventDefinitions()->create([
            'name' => $name,
            'schema' => EventIngress::validateSchema($data['schema'] ?? null),
        ]);

        return response()->json(['data' => $event->present()], 201);
    }

    public function update(Request $request, EventDefinition $event): JsonResponse
    {
        abort_unless($event->user_id === $request->account()->id, 404);
        $data = $request->validate(['schema' => ['nullable', 'array']]);

        $event->update(['schema' => EventIngress::validateSchema($data['schema'] ?? null)]);

        return response()->json(['data' => $event->present()]);
    }

    public function destroy(Request $request, EventDefinition $event): JsonResponse
    {
        abort_unless($event->user_id === $request->account()->id, 404);
        $event->delete();

        return response()->json(['data' => true]);
    }

    public function log(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['nullable', 'string', 'max:120'], 'email' => ['nullable', 'string', 'max:255']]);

        $page = $request->account()->contactEvents()
            ->when($data['name'] ?? null, fn ($q, $n) => $q->where('name', $n))
            ->when($data['email'] ?? null, fn ($q, $e) => $q->where('email', 'like', '%'.addcslashes(strtolower($e), '%_\\').'%'))
            ->latest('id')
            ->paginate($this->perPage($request, 25))
            ->through(fn ($e) => $e->present());

        return response()->json($page);
    }

    /** Send an event from the dashboard (the Events page "Send test event"). */
    public function send(Request $request, EventIngress $ingress): JsonResponse
    {
        $record = $ingress->send($request->account(), $request->only(['event', 'email', 'contact_id', 'payload']), 'dashboard');

        return response()->json(['data' => $record->present()], 202);
    }
}
