<?php

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use App\Models\EventDefinition;
use App\Models\User;
use App\Support\AutomationGraph;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * "Build with AI" for the automation editor: a plain-language description
 * in, a draft graph out. Nothing is saved - the editor shows the draft as an
 * unsaved change for the person to review.
 *
 * The output goes through AutomationGraph::check() exactly like a graph
 * typed on the canvas. A structural failure is fed back once for a repair;
 * config issues (no sender picked yet) are normal and returned as issues.
 *
 * Structured outputs constrain the response to the schema. Step configs
 * differ per type, so each one travels as a JSON string and is decoded here.
 */
class AutomationAiDrafter
{
    public const MAX_PROMPT = 2000;

    public function __construct(protected AnthropicConfig $config) {}

    /**
     * @param  array{steps?: list<array>, connections?: list<array>}|null  $current
     * @return array{name: string, steps: list<array>, connections: list<array>, issues: list<array>}
     *
     * @throws RuntimeException when the model fails or refuses
     */
    public function draft(User $account, string $prompt, ?array $current = null): array
    {
        $system = $this->systemPrompt($account);
        $user = "Build this automation:\n\n".trim($prompt);
        if ($current && ! empty($current['steps']) && count($current['steps']) > 1) {
            $user .= "\n\nThe automation currently looks like this - change it as asked, keeping step keys where a step stays:\n"
                .json_encode(['steps' => $current['steps'], 'connections' => $current['connections'] ?? []], JSON_UNESCAPED_SLASHES);
        }

        $messages = [['role' => 'user', 'content' => $user]];
        $out = $this->decode($this->send($system, $messages));

        try {
            $checked = AutomationGraph::check($account, $out['steps'], $out['connections']);
        } catch (ValidationException $e) {
            // One repair round with the validator's own words.
            $messages[] = ['role' => 'assistant', 'content' => json_encode($out['raw'])];
            $messages[] = ['role' => 'user', 'content' => 'That graph was rejected: '
                .collect($e->errors())->flatten()->implode(' ')
                .' Return the corrected automation.'];
            $out = $this->decode($this->send($system, $messages));
            try {
                $checked = AutomationGraph::check($account, $out['steps'], $out['connections']);
            } catch (ValidationException $e) {
                throw new RuntimeException('The AI could not build a valid automation from that. Try describing it differently.');
            }
        }

        return [
            'name' => $out['name'],
            'steps' => $checked['graph']['steps'],
            'connections' => $checked['graph']['connections'],
            'issues' => $checked['issues'],
        ];
    }

    /**
     * One Messages API call; returns the JSON text. Separate so tests can
     * swap the network out.
     */
    protected function send(string $system, array $messages): string
    {
        $client = new Client(apiKey: $this->config->apiKey(), requestOptions: ['timeout' => 120, 'maxRetries' => 1]);

        try {
            $message = $client->beta->messages->create(
                maxTokens: 16000,
                messages: $messages,
                model: $this->config->model(),
                system: $system,
                outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => self::schema()]],
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
            );
        } catch (AuthenticationException|PermissionDeniedException $e) {
            Log::error('automation ai: the Anthropic key was refused', ['error' => $e->getMessage()]);
            throw new RuntimeException('AI building is not set up correctly. Please contact support.');
        } catch (APIException $e) {
            Log::warning('automation ai: request failed', ['error' => $e->getMessage()]);
            throw new RuntimeException('The AI service is not answering right now. Try again in a minute.');
        }

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('The AI declined to build that automation.');
        }
        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('That automation is too large to build in one go. Describe a smaller one.');
        }

        $text = null;
        foreach ($message->content as $block) {
            if (($block->type ?? null) === 'text') {
                $text = $block->text; // the last text block is the answer
            }
        }
        if ($text === null) {
            throw new RuntimeException('The AI returned nothing usable. Try again.');
        }

        return $text;
    }

    /** @return array{name: string, steps: list<array>, connections: list<array>, raw: array} */
    protected function decode(string $json): array
    {
        $raw = json_decode($json, true);
        if (! is_array($raw) || ! is_array($raw['steps'] ?? null)) {
            throw new RuntimeException('The AI returned something that is not an automation. Try again.');
        }

        $steps = [];
        foreach ($raw['steps'] as $s) {
            $config = is_string($s['config_json'] ?? null) ? json_decode($s['config_json'], true) : null;
            $steps[] = [
                'key' => (string) ($s['key'] ?? ''),
                'type' => (string) ($s['type'] ?? ''),
                'config' => is_array($config) ? $config : [],
            ];
        }
        $connections = [];
        foreach ((array) ($raw['connections'] ?? []) as $c) {
            $connections[] = [
                'from' => (string) ($c['from'] ?? ''),
                'to' => (string) ($c['to'] ?? ''),
                'type' => (string) ($c['type'] ?? 'default'),
            ];
        }

        return [
            'name' => mb_substr(trim((string) ($raw['name'] ?? '')) ?: 'Untitled automation', 0, 120),
            'steps' => $steps,
            'connections' => $connections,
            'raw' => $raw,
        ];
    }

    public static function schema(): array
    {
        $types = array_keys(AutomationGraph::TYPES);
        $branches = array_values(array_unique(array_merge(...array_values(AutomationGraph::TYPES))));

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['name', 'steps', 'connections'],
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'Short name for the automation.'],
                'steps' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['key', 'type', 'config_json'],
                        'properties' => [
                            'key' => ['type' => 'string', 'description' => 'Unique, letters/digits/-/_ only, e.g. "welcome-email".'],
                            'type' => ['type' => 'string', 'enum' => $types],
                            'config_json' => ['type' => 'string', 'description' => 'The step config as a JSON object string.'],
                        ],
                    ],
                ],
                'connections' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['from', 'to', 'type'],
                        'properties' => [
                            'from' => ['type' => 'string'],
                            'to' => ['type' => 'string'],
                            'type' => ['type' => 'string', 'enum' => $branches],
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function systemPrompt(User $account): string
    {
        $events = $account->eventDefinitions()->orderBy('name')->limit(100)->get(['name', 'schema'])
            ->map(fn ($e) => $e->name.($e->schema ? ' (payload fields: '.implode(', ', array_keys((array) $e->schema)).')' : ''))
            ->all();
        $builtIns = implode(', ', EventDefinition::BUILT_INS);
        $groups = $account->contactGroups()->orderBy('name')->limit(100)->get(['id', 'name'])
            ->map(fn ($g) => "{$g->id} = {$g->name}")->all();
        $domains = $account->domains()->where('verification_status', 'verified')->pluck('domain')->all();

        $eventsText = $events ? implode('; ', $events) : 'none defined yet - invent clear names like "user.created"';
        $groupsText = $groups ? implode('; ', $groups) : 'none';
        $domainsText = $domains ? implode(', ', $domains) : 'none verified yet';

        return <<<TXT
You design email automations for Sendscape, an email platform. An automation is a graph: exactly one trigger step, then steps joined by connections. Answer with the automation only.

STEP TYPES and their config (config_json is this object as a JSON string):
- trigger: {"event_name": "..."} - the event that starts a run. Key it "trigger".
- send_email: {"from": "name@verified-domain", "from_name": "...", "reply_to": null, "subject": "...", "html": "<p>...</p>", "editor_mode": "rich"}
- delay: {"duration": "2 days"} - a number and minutes|hours|days|weeks, 1 minute to 30 days.
- wait_for_event: {"event_name": "...", "timeout": "3 days", "filter_rule": null} - leaves by "event_received" or "timeout".
- condition: a rule object, leaves by "condition_met" (yes) or "condition_not_met" (no). Rule: {"type":"rule","field":"contact.plan","operator":"eq","value":"pro"} or {"type":"and"|"or","rules":[...]}. Fields start with "event." or "contact.". Operators: eq, neq, gt, gte, lt, lte, contains, starts_with, ends_with, exists, is_empty.
- contact_update: {"first_name"?: ..., "last_name"?: ..., "properties"?: {"key": "value"}, "unsubscribed"?: true}
- add_to_group / remove_from_group: {"group_id": <id>}
- contact_delete: {} - ends the run, no outgoing connection.
- webhook: {"url": "https://...", "secret": null, "headers": null}

CONNECTIONS: {"from": key, "to": key, "type": branch}. Every step except condition and wait_for_event leaves by "default". Each branch leads to at most one step. No loops, nothing points back to the trigger, every step must be reachable from the trigger. A branch may be left unconnected to end the run there.

EMAIL CONTENT: write real, friendly copy in simple HTML (<p>, <a>, <strong>, <ul>). Merge tags: {{contact.first_name|there}}, {{contact.email}}, {{event.<field>}}. Use the language the request is written in.

THIS ACCOUNT:
- Its events: {$eventsText}. Built-in events: {$builtIns}.
- Contact groups (id = name): {$groupsText}.
- Verified sending domains: {$domainsText}. Use one of these for "from" (e.g. hello@domain); if there is none, leave "from" as "".

Keep it as small as the request allows. Use clear step keys like "welcome-email", "wait-2-days".
TXT;
    }
}
