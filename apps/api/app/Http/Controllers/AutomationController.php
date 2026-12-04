<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PerPage;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Contact;
use App\Models\User;
use App\Services\AnthropicConfig;
use App\Services\AutomationAiDrafter;
use App\Services\AutomationEngine;
use App\Services\SendCore;
use App\Support\AutomationGraph;
use App\Support\Brand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Dashboard automations. The public /v1/automations controller and the MCP
 * tools call these same actions (MCP via CallsDashboard), so the rules live
 * here once: graph validation is AutomationGraph's, enabling refuses while
 * any config issue is open.
 */
class AutomationController extends Controller
{
    use PerPage;

    /** Per-account cap - generous; a runaway script is the case it exists for. */
    public const MAX_AUTOMATIONS = 100;

    public function index(Request $request): JsonResponse
    {
        $page = $request->account()->automations()
            ->with('currentVersion')
            ->withCount(['runs as runs_active_count' => fn ($q) => $q->whereIn('status', AutomationRun::ACTIVE)])
            ->latest('updated_at')->latest('id')
            ->paginate($this->perPage($request, 50))
            ->through(fn (Automation $a) => $a->present(withGraph: false) + ['steps_count' => count($a->graph()['steps'])]);

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->account();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(Automation::STATUSES)],
            'steps' => ['nullable', 'array', 'required_with:connections'],
            'connections' => ['nullable', 'array'],
            'layout' => ['nullable', 'array', 'max:'.AutomationGraph::MAX_STEPS],
        ]);

        if ($user->automations()->count() >= self::MAX_AUTOMATIONS) {
            return response()->json(['message' => 'You have reached the limit of '.self::MAX_AUTOMATIONS.' automations.'], 422);
        }

        $checked = AutomationGraph::check(
            $user,
            $data['steps'] ?? [['key' => 'trigger', 'type' => 'trigger', 'config' => ['event_name' => '']]],
            $data['connections'] ?? [],
        );

        if (($data['status'] ?? 'disabled') === 'enabled' && $checked['issues']) {
            return $this->issuesResponse($checked['issues']);
        }

        $automation = DB::transaction(function () use ($user, $data, $checked) {
            $automation = $user->automations()->create([
                'name' => $data['name'],
                'status' => $data['status'] ?? 'disabled',
            ]);
            $automation->saveGraph($checked['graph']);
            if (isset($data['layout'])) {
                $automation->forceFill(['layout' => Automation::cleanLayout($data['layout'], $checked['graph'])])->save();
            }

            return $automation;
        });

        return response()->json(['data' => $automation->present() + ['issues' => $checked['issues']]], 201);
    }

    public function show(Request $request, Automation $automation): JsonResponse
    {
        $this->own($request, $automation);
        $automation->loadCount(['runs as runs_active_count' => fn ($q) => $q->whereIn('status', AutomationRun::ACTIVE)]);

        return response()->json(['data' => $automation->present() + ['issues' => $this->issues($request->account(), $automation)]]);
    }

    public function update(Request $request, Automation $automation): JsonResponse
    {
        $this->own($request, $automation);
        $user = $request->account();

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(Automation::STATUSES)],
            'steps' => ['sometimes', 'array', 'required_with:connections'],
            'connections' => ['sometimes', 'array', 'present_with:steps'], // [] is valid: a lone trigger
            'layout' => ['sometimes', 'nullable', 'array', 'max:'.AutomationGraph::MAX_STEPS],
        ]);

        $checked = array_key_exists('steps', $data)
            ? AutomationGraph::check($user, $data['steps'], $data['connections'] ?? [])
            : null;

        $willBeEnabled = ($data['status'] ?? $automation->status) === 'enabled';
        $issues = $checked ? $checked['issues'] : ($willBeEnabled ? $this->issues($user, $automation) : []);
        if ($willBeEnabled && $issues) {
            return $this->issuesResponse($issues);
        }

        DB::transaction(function () use ($automation, $data, $checked) {
            $automation->fill(array_intersect_key($data, array_flip(['name', 'status'])))->save();
            if ($checked && $checked['graph'] !== $automation->graph()) {
                $automation->saveGraph($checked['graph']);
            }
            // Canvas positions are display data: never a new version, and
            // keys for steps that no longer exist are dropped.
            if (array_key_exists('layout', $data)) {
                $automation->forceFill(['layout' => Automation::cleanLayout($data['layout'], $automation->graph())])->save();
            }
            $automation->touch();
        });

        $automation->loadCount(['runs as runs_active_count' => fn ($q) => $q->whereIn('status', AutomationRun::ACTIVE)]);

        return response()->json(['data' => $automation->present() + ['issues' => $issues]]);
    }

    public function destroy(Request $request, Automation $automation): JsonResponse
    {
        $this->own($request, $automation);
        $automation->delete(); // runs, steps and versions cascade

        return response()->json(['data' => true]);
    }

    public function enable(Request $request, Automation $automation): JsonResponse
    {
        $request->merge(['status' => 'enabled']);

        return $this->update($request, $automation);
    }

    /**
     * Stop = no NEW runs. Runs already in progress carry on to the end, as in
     * Resend; cancel a run individually to stop it.
     */
    public function stop(Request $request, Automation $automation): JsonResponse
    {
        $this->own($request, $automation);
        $automation->forceFill(['status' => 'disabled'])->save();

        return response()->json(['data' => $automation->present()]);
    }

    public function runs(Request $request, Automation $automation): JsonResponse
    {
        $this->own($request, $automation);
        $data = $request->validate(['status' => ['nullable', Rule::in(AutomationRun::STATUSES)]]);

        $page = $automation->runs()
            ->with('contact:id,email')
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->latest('id')
            ->paginate($this->perPage($request, 25))
            ->through(fn (AutomationRun $r) => $r->present());

        return response()->json($page);
    }

    /**
     * Run the automation once for one contact, now - enabled or not. Meant
     * for the sandbox mailboxes (delivered@sandbox.sendscape.ai), which are
     * created as a contact on first use; a real address must already be one.
     */
    public function test(Request $request, AutomationEngine $engine, Automation $automation): JsonResponse
    {
        $this->own($request, $automation);
        $user = $request->account();

        $data = $request->validate([
            'email' => ['required_without:contact_id', 'nullable', 'email', 'max:255'],
            'contact_id' => ['nullable', 'integer'],
            'payload' => ['nullable', 'array'],
        ]);

        if ($issues = $this->issues($user, $automation)) {
            return $this->issuesResponse($issues);
        }

        $contact = isset($data['contact_id'])
            ? $user->contacts()->find($data['contact_id'])
            : $user->contacts()->where('email', Contact::normalizeEmail($data['email']))->first();

        if (! $contact && isset($data['email']) && SendCore::isSandboxAddress($data['email'])) {
            $contact = $user->contacts()->create(['email' => $data['email']]);
        }
        abort_unless($contact, 422, 'Pick one of your contacts, or a sandbox address such as delivered@'.Brand::sandboxDomain().'.');

        $record = $user->contactEvents()->create([
            'contact_id' => $contact->id, 'email' => $contact->email, 'name' => (string) $automation->trigger_event,
            'payload' => $data['payload'] ?? null, 'source' => 'dashboard', 'occurred_at' => now(),
        ]);
        $run = $engine->enrol($automation->load('currentVersion'), $contact, $data['payload'] ?? [], $record);

        return response()->json(['data' => $run->fresh(['contact', 'steps', 'version'])->present(withSteps: true)], 201);
    }

    /**
     * "Build with AI": turn a description into a draft graph. Nothing is
     * saved; the editor shows it as an unsaved change.
     */
    public function aiDraft(Request $request, AnthropicConfig $ai, AutomationAiDrafter $drafter): JsonResponse
    {
        abort_unless($ai->available(), 503, 'AI building is not available right now.');

        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:3', 'max:'.AutomationAiDrafter::MAX_PROMPT],
            'current' => ['nullable', 'array'],
            'current.steps' => ['nullable', 'array', 'max:'.AutomationGraph::MAX_STEPS],
            'current.connections' => ['nullable', 'array'],
        ]);

        try {
            $draft = $drafter->draft($request->account(), $data['prompt'], $data['current'] ?? null);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'ai_failed'], 422);
        }

        return response()->json(['data' => $draft]);
    }

    /** @return list<array{step: ?string, message: string}> */
    protected function issues(User $user, Automation $automation): array
    {
        $graph = $automation->graph();
        if ($graph['steps'] === []) {
            return [['step' => null, 'message' => 'Add a trigger.']];
        }

        return AutomationGraph::check($user, $graph['steps'], $graph['connections'])['issues'];
    }

    protected function issuesResponse(array $issues): JsonResponse
    {
        return response()->json([
            'message' => 'Finish setting up every step before enabling: '.$issues[0]['message'],
            'issues' => $issues,
        ], 422);
    }

    protected function own(Request $request, Automation $automation): void
    {
        abort_unless($automation->user_id === $request->account()->id, 404);
    }
}
