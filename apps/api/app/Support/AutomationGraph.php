<?php

namespace App\Support;

use App\Exceptions\UnsafeUrl;
use App\Models\EventDefinition;
use App\Models\User;
use App\Services\SendCore;
use App\Support\Brand;
use Illuminate\Validation\ValidationException;

/**
 * The one validator for an automation graph - dashboard, public API and MCP
 * all go through check(). Shape follows Resend:
 *
 *   steps:       [{key, type, config}]
 *   connections: [{from, to, type}]   type defaults to "default"
 *
 * Two levels of problem, on purpose. A STRUCTURAL problem (unknown type, a
 * dangling connection, a cycle, two triggers) makes the graph meaningless, so
 * check() throws and nothing is saved. A CONFIG problem (a send step with no
 * subject yet) is normal while someone is still building on the canvas, so
 * it is returned as an issue: the graph saves, the canvas marks the node, and
 * the automation cannot be enabled until the list is empty.
 */
final class AutomationGraph
{
    /** step type => connection types it may leave by. */
    public const TYPES = [
        'trigger' => ['default'],
        'send_email' => ['default'],
        'delay' => ['default'],
        'wait_for_event' => ['event_received', 'timeout'],
        'condition' => ['condition_met', 'condition_not_met'],
        'contact_update' => ['default'],
        'add_to_group' => ['default'],
        'remove_from_group' => ['default'],
        'contact_delete' => [],
        'webhook' => ['default'],
    ];

    public const MAX_STEPS = 100;

    public const KEY_PATTERN = '/^[A-Za-z0-9_\-]{1,64}$/';

    /**
     * @return array{graph: array{steps: list<array>, connections: list<array>}, issues: list<array{step: ?string, message: string}>}
     *
     * @throws ValidationException
     */
    public static function check(User $account, mixed $steps, mixed $connections): array
    {
        if (! is_array($steps) || ! array_is_list($steps) || $steps === []) {
            self::fail('steps', 'An automation needs at least a trigger step.');
        }
        if (count($steps) > self::MAX_STEPS) {
            self::fail('steps', 'An automation can have at most '.self::MAX_STEPS.' steps.');
        }
        if (! is_array($connections ?? []) || ! array_is_list($connections ?? [])) {
            self::fail('connections', 'Connections must be a list.');
        }

        // --- steps -------------------------------------------------------
        $byKey = [];
        $clean = [];
        foreach ($steps as $i => $step) {
            if (! is_array($step)) {
                self::fail("steps.$i", 'Each step must be an object.');
            }
            $key = $step['key'] ?? null;
            $type = $step['type'] ?? null;
            if (! is_string($key) || ! preg_match(self::KEY_PATTERN, $key)) {
                self::fail("steps.$i.key", 'Step keys are 1-64 letters, digits, "-" or "_".');
            }
            if (isset($byKey[$key])) {
                self::fail("steps.$i.key", "Two steps share the key \"$key\".");
            }
            if (! is_string($type) || ! array_key_exists($type, self::TYPES)) {
                self::fail("steps.$i.type", 'Unknown step type.');
            }
            $config = $step['config'] ?? [];
            if (! is_array($config)) {
                self::fail("steps.$i.config", 'A step config must be an object.');
            }
            $byKey[$key] = $type;
            $clean[] = ['key' => $key, 'type' => $type, 'config' => $config];
        }

        $triggers = array_keys(array_filter($byKey, fn ($t) => $t === 'trigger'));
        if (count($triggers) !== 1) {
            self::fail('steps', 'An automation has exactly one trigger step.');
        }
        $root = $triggers[0];

        // --- connections ---------------------------------------------------
        $out = [];
        $edges = [];
        $seen = [];
        $indegree = [];
        foreach ($connections ?? [] as $i => $c) {
            if (! is_array($c)) {
                self::fail("connections.$i", 'Each connection must be an object.');
            }
            $from = $c['from'] ?? null;
            $to = $c['to'] ?? null;
            $type = $c['type'] ?? 'default';
            if (! is_string($from) || ! isset($byKey[$from])) {
                self::fail("connections.$i.from", 'A connection starts at a step that does not exist.');
            }
            if (! is_string($to) || ! isset($byKey[$to])) {
                self::fail("connections.$i.to", 'A connection points to a step that does not exist.');
            }
            if (! in_array($type, self::TYPES[$byKey[$from]], true)) {
                $allowed = self::TYPES[$byKey[$from]];
                self::fail("connections.$i.type", $allowed === []
                    ? "\"$from\" ends the automation and cannot connect onward."
                    : "\"$from\" connects with ".implode(' or ', $allowed).'.');
            }
            if ($to === $root || $to === $from) {
                self::fail("connections.$i.to", 'A connection cannot point back to the trigger or to itself.');
            }
            if (isset($seen["$from|$type"])) {
                self::fail("connections.$i", "\"$from\" has two \"$type\" connections.");
            }
            $seen["$from|$type"] = true;
            $edges[$from][] = $to;
            $indegree[$to] = ($indegree[$to] ?? 0) + 1;
            $out[] = ['from' => $from, 'to' => $to, 'type' => $type];
        }

        // --- shape: acyclic everywhere, reachability is an issue -----------
        // The canvas lets people drop a step and wire it later, so a step the
        // trigger cannot reach is a draft in progress, not a broken graph: it
        // saves, gets an issue, and blocks enabling like any config issue.
        // The engine only ever follows connections from the trigger, so an
        // unreached step can never run. A cycle is still structural - it is
        // checked from every step, not just the trigger, so an unconnected
        // island cannot hide one.
        $state = [];
        $visit = function (string $node) use (&$visit, &$state, $edges) {
            $state[$node] = 1;
            foreach ($edges[$node] ?? [] as $next) {
                if (($state[$next] ?? 0) === 1) {
                    self::fail('connections', 'Connections cannot loop back to an earlier step.');
                }
                if (($state[$next] ?? 0) === 0) {
                    $visit($next);
                }
            }
            $state[$node] = 2;
        };
        $visit($root);
        $reachable = $state;
        foreach (array_keys($byKey) as $key) {
            if (! isset($state[$key])) {
                $visit($key);
            }
        }

        // --- configs -------------------------------------------------------
        $issues = [];
        foreach (array_keys($byKey) as $key) {
            if (! isset($reachable[$key])) {
                $issues[] = ['step' => $key, 'message' => 'Connect this step to the flow, or delete it.'];
            }
        }
        foreach ($clean as &$step) {
            [$step['config'], $problems] = self::config($account, $step['type'], $step['config']);
            foreach ($problems as $message) {
                $issues[] = ['step' => $step['key'], 'message' => $message];
            }
        }
        unset($step);

        return ['graph' => ['steps' => $clean, 'connections' => $out], 'issues' => $issues];
    }

    /**
     * Normalise one step config and list what is still missing or wrong.
     *
     * @return array{0: array, 1: list<string>}
     */
    public static function config(User $account, string $type, array $c): array
    {
        $p = [];

        switch ($type) {
            case 'trigger':
                $c = ['event_name' => self::str($c['event_name'] ?? null)];
                if ($m = self::eventNameProblem($c['event_name'], allowBuiltIn: true)) {
                    $p[] = $m;
                }
                break;

            case 'wait_for_event':
                $c = [
                    'event_name' => self::str($c['event_name'] ?? null),
                    'timeout' => self::str($c['timeout'] ?? null) ?: null,
                    'filter_rule' => is_array($c['filter_rule'] ?? null) && ($c['filter_rule'] ?? []) !== [] ? $c['filter_rule'] : null,
                ];
                if ($m = self::eventNameProblem($c['event_name'], allowBuiltIn: true)) {
                    $p[] = $m;
                }
                if ($c['timeout'] !== null && ($m = Duration::problem($c['timeout']))) {
                    $p[] = 'Timeout: '.$m;
                }
                if ($c['filter_rule'] !== null && ($m = AutomationRules::problem($c['filter_rule'], ['event', 'contact'], ['event', 'contact']))) {
                    $p[] = 'Filter: '.$m;
                }
                break;

            case 'delay':
                $c = ['duration' => self::str($c['duration'] ?? null)];
                if ($m = Duration::problem($c['duration'])) {
                    $p[] = $m;
                }
                break;

            case 'condition':
                // The rule IS the config, as in Resend.
                if ($m = AutomationRules::problem($c, ['event', 'contact', 'wait_events'], ['event', 'contact', 'wait_events'])) {
                    $p[] = $m;
                }
                break;

            case 'send_email':
                $c = [
                    'from' => self::str($c['from'] ?? null),
                    'from_name' => self::str($c['from_name'] ?? null) ?: null,
                    'reply_to' => self::str($c['reply_to'] ?? null) ?: null,
                    'subject' => self::str($c['subject'] ?? null),
                    'html' => is_string($c['html'] ?? null) ? $c['html'] : '',
                    'editor_mode' => in_array($c['editor_mode'] ?? null, ['rich', 'html'], true) ? $c['editor_mode'] : 'rich',
                ];
                if ($c['from'] === '' || ! filter_var($c['from'], FILTER_VALIDATE_EMAIL)) {
                    $p[] = 'Choose a sender address.';
                } elseif (strcasecmp($c['from'], Brand::sandboxFrom()) !== 0) {
                    $host = strtolower(substr(strrchr($c['from'], '@'), 1));
                    if (! $account->domains()->where('domain', $host)->exists()) {
                        $p[] = "The sender must be on one of your domains ($host is not).";
                    }
                }
                if ($c['reply_to'] !== null && ! filter_var($c['reply_to'], FILTER_VALIDATE_EMAIL)) {
                    $p[] = 'Reply-to must be an email address.';
                }
                if ($c['from_name'] !== null && mb_strlen($c['from_name']) > 100) {
                    $p[] = 'The sender name is limited to 100 characters.';
                }
                if ($c['subject'] === '') {
                    $p[] = 'Add a subject.';
                } elseif (mb_strlen($c['subject']) > 998) {
                    $p[] = 'The subject is too long.';
                }
                if (trim(strip_tags($c['html'])) === '' && ! str_contains($c['html'], '<img')) {
                    $p[] = 'Write the email content.';
                } elseif (strlen($c['html']) > 512000) {
                    $p[] = 'The email content is larger than 500 KB.';
                }
                break;

            case 'contact_update':
                $out = [];
                foreach (['first_name', 'last_name'] as $f) {
                    if (array_key_exists($f, $c) && $c[$f] !== null && $c[$f] !== '') {
                        if (! self::valueOk($c[$f])) {
                            $p[] = "\"$f\" must be text or a variable.";
                        }
                        $out[$f] = $c[$f];
                    }
                }
                if (array_key_exists('unsubscribed', $c) && $c['unsubscribed'] !== null) {
                    // Only ever towards unsubscribed. Re-subscribing someone
                    // who opted out is a person's decision, never a flow's.
                    if ($c['unsubscribed'] !== true) {
                        $p[] = 'An automation can unsubscribe a contact, but not re-subscribe one.';
                    }
                    $out['unsubscribed'] = true;
                }
                if (isset($c['properties'])) {
                    if (! is_array($c['properties']) || array_is_list($c['properties']) && $c['properties'] !== []) {
                        $p[] = 'Properties must be a key/value map.';
                    } else {
                        if (count($c['properties']) > 20) {
                            $p[] = 'Update at most 20 properties in one step.';
                        }
                        foreach ($c['properties'] as $k => $v) {
                            if (! is_string($k) || ! preg_match('/^[a-z0-9_]{1,40}$/', $k)) {
                                $p[] = 'Property names are lowercase letters, digits and "_" (max 40).';
                                break;
                            }
                            if (! self::valueOk($v, allowScalar: true)) {
                                $p[] = "Property \"$k\" must be text, a number, true/false or a variable.";
                            }
                        }
                        $out['properties'] = $c['properties'];
                    }
                }
                if ($out === []) {
                    $p[] = 'Choose at least one field to update.';
                }
                $c = $out;
                break;

            case 'add_to_group':
            case 'remove_from_group':
                $id = $c['group_id'] ?? null;
                $c = ['group_id' => is_numeric($id) ? (int) $id : null];
                if ($c['group_id'] === null || ! $account->contactGroups()->whereKey($c['group_id'])->exists()) {
                    $p[] = 'Choose a contact group.';
                }
                break;

            case 'contact_delete':
                $c = [];
                break;

            case 'webhook':
                $headers = is_array($c['headers'] ?? null) ? $c['headers'] : [];
                $c = [
                    'url' => self::str($c['url'] ?? null),
                    'secret' => self::str($c['secret'] ?? null) ?: null,
                    'headers' => $headers === [] ? null : $headers,
                ];
                if ($c['url'] === '') {
                    $p[] = 'Add the URL to call.';
                } else {
                    try {
                        OutboundUrl::assertSafe($c['url']);
                    } catch (UnsafeUrl $e) {
                        $p[] = $e->getMessage();
                    }
                }
                if ($c['secret'] !== null && strlen($c['secret']) > 200) {
                    $p[] = 'The signing secret is limited to 200 characters.';
                }
                if (count($headers) > 10) {
                    $p[] = 'At most 10 custom headers.';
                }
                foreach ($headers as $name => $value) {
                    if (! is_string($name) || ! preg_match('/^[A-Za-z0-9\-]{1,64}$/', $name) || ! is_string($value) || strlen($value) > 1000) {
                        $p[] = 'Header names are letters, digits and "-"; values are text up to 1000 characters.';
                        break;
                    }
                }
                break;
        }

        return [$c, $p];
    }

    public static function eventNameProblem(string $name, bool $allowBuiltIn): ?string
    {
        if ($name === '') {
            return 'Choose an event.';
        }
        if (! preg_match(EventDefinition::NAME_PATTERN, $name)) {
            return 'Event names are up to 120 letters, digits, ".", "_", "-" or ":".';
        }
        if (str_starts_with($name, EventDefinition::RESERVED_PREFIX)
            && ! ($allowBuiltIn && in_array($name, EventDefinition::BUILT_INS, true))) {
            return 'The "sendscape:" prefix is reserved for built-in events.';
        }

        return null;
    }

    /** A literal string or a {var: event.*|contact.*} reference. */
    private static function valueOk(mixed $v, bool $allowScalar = false): bool
    {
        if (is_array($v)) {
            return isset($v['var']) && is_string($v['var'])
                && preg_match('/^(event|contact)\.[A-Za-z0-9_.:\-]{1,200}$/', $v['var']);
        }
        if (is_string($v)) {
            return mb_strlen($v) <= 255;
        }

        return $allowScalar && (is_int($v) || is_float($v) || is_bool($v));
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
