<?php

namespace App\Services;

use App\Contracts\QuotaPolicy;
use App\Exceptions\SendRejected;
use App\Exceptions\UnsafeUrl;
use App\Jobs\AdvanceAutomationRun;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationRunStep;
use App\Models\AutomationVersion;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\ContactUnsubscribe;
use App\Models\QuotaCounter;
use App\Models\User;
use App\Rules\PropertyMap;
use App\Support\AutomationRules;
use App\Support\BroadcastHtml;
use App\Support\Duration;
use App\Support\MergeTags;
use App\Support\OutboundUrl;
use App\Support\WebhookSignature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Runs automations. Three entry points, each safe to call twice:
 *
 *   ingest()  an event arrived: resume runs waiting for it, then enrol new
 *             runs in every enabled automation it triggers.
 *   advance() execute a run's steps until it parks (delay / wait) or ends.
 *             Called from the AdvanceAutomationRun job, never inline.
 *   wake()    a parked run's time is up (delay over, wait timed out).
 *
 * A run is claimed with a per-run cache lock rather than a long DB
 * transaction: a send step talks to SES, and holding a row lock across a
 * network call is how the broadcast worker learned to pace itself. Every
 * status flip that hands a run from one entry point to another is a
 * conditional UPDATE, so two workers can never both pick it up.
 */
class AutomationEngine
{
    /** Steps executed per job before it re-queues itself (keeps a job short). */
    public const STEPS_PER_TICK = 50;

    /**
     * A run still `running` this long after its last write has lost its job
     * (dispatch rolled back, queue row lost, worker killed mid-step). Well
     * past the job timeout (120s x 3 tries), so a live job is never doubled -
     * and if one were, the per-run lock makes the second a no-op.
     */
    public const STUCK_AFTER_MINUTES = 15;

    public function __construct(protected SendCore $core, protected AutomationSwitch $switch) {}

    /** Is anyone listening for this event? Lets built-in hooks skip all work. */
    public function hasListeners(User $account, string $event): bool
    {
        if ($this->switch->paused()) {
            return false;
        }

        return $account->automations()->where('status', 'enabled')->where('trigger_event', $event)->exists()
            || $account->automationRuns()->where('status', 'waiting')->where('waiting_for', $event)->exists();
    }

    /** Is a run of this contact parked on a wait_for_event for this event? */
    public function isAwaited(User $account, string $event, Contact $contact): bool
    {
        if ($this->switch->paused()) {
            return false;
        }

        return $account->automationRuns()->where('status', 'waiting')->where('waiting_for', $event)
            ->where('contact_id', $contact->id)->exists();
    }

    /**
     * $enrol = false only resumes runs already waiting for the event and
     * starts none: an open/click on mail an automation sent must still end
     * "wait until opened", but never trigger a new run (M19 self-feeding).
     */
    public function ingest(User $account, string $event, ?Contact $contact, array $payload = [], string $source = 'api', ?string $email = null, bool $enrol = true): ContactEvent
    {
        $record = $account->contactEvents()->create([
            'contact_id' => $contact?->id,
            'email' => $contact?->email ?? $email,
            'name' => $event,
            'payload' => $payload ?: null,
            'source' => $source,
            'occurred_at' => now(),
        ]);

        // Paused: the event is in the log, but nothing runs off it.
        if (! $contact || $this->switch->paused()) {
            return $record;
        }

        // 1. Resume: runs of this contact parked on a wait_for_event for it.
        $waiting = $account->automationRuns()
            ->with('version')
            ->where('status', 'waiting')
            ->where('waiting_for', $event)
            ->where('contact_id', $contact->id)
            ->get();

        foreach ($waiting as $run) {
            $step = $run->version?->step((string) $run->current_step_key);
            if (! $step || $step['type'] !== 'wait_for_event') {
                continue;
            }

            $filter = $step['config']['filter_rule'] ?? null;
            if ($filter) {
                $base = $this->contextFor($run, $contact);
                // The filter reads the INCOMING event as `event.`; its values
                // may reference the event that STARTED the run.
                $fieldCtx = ['event' => $payload, 'contact' => $base['contact']];
                if (! AutomationRules::evaluate($filter, $fieldCtx, $base)) {
                    continue;
                }
            }

            $context = $run->context ?? [];
            $context['wait_events'][$event] = $payload;

            $claimed = AutomationRun::whereKey($run->id)
                ->where('status', 'waiting')
                ->where('current_step_key', $run->current_step_key)
                ->update([
                    'status' => 'running',
                    'waiting_for' => null,
                    'wake_at' => null,
                    'context' => json_encode($context),
                    'current_step_key' => $run->version->next($step['key'], 'event_received'),
                    'updated_at' => now(),
                ]);

            if ($claimed) {
                $this->finishParkedStep($run, $step['key'], ['received' => true, 'event' => $event]);
                $this->dispatch($run->id);
            }
        }

        if (! $enrol) {
            return $record;
        }

        // 2. Enrol: every enabled automation this event triggers.
        $automations = $account->automations()
            ->where('status', 'enabled')
            ->where('trigger_event', $event)
            ->whereNotNull('current_version_id')
            ->get();

        foreach ($automations as $automation) {
            if (! $this->mayEnrol($automation, $contact)) {
                continue;
            }
            $this->enrol($automation, $contact, $payload, $record);
        }

        return $record;
    }

    /**
     * Re-entry guard for event-triggered enrolment: one active run per
     * contact per automation, and at most one enrolment per
     * marketing.automation.reentry_seconds. A burst of the same event - or an
     * automation whose own mail feeds its trigger - cannot fan out runs.
     * The manual "enrol a contact" endpoint calls enrol() directly and is
     * not limited by this.
     */
    protected function mayEnrol(Automation $automation, Contact $contact): bool
    {
        $active = AutomationRun::where('automation_id', $automation->id)
            ->where('contact_id', $contact->id)
            ->whereIn('status', AutomationRun::ACTIVE)
            ->exists();
        if ($active) {
            return false;
        }

        $seconds = (int) config('marketing.automation.reentry_seconds', 60);

        // Atomic claim: two copies of one event arriving together enrol once.
        return $seconds <= 0 || Cache::add("automation:enrol:{$automation->id}:{$contact->id}", 1, $seconds);
    }

    public function enrol(Automation $automation, Contact $contact, array $payload, ?ContactEvent $record = null): AutomationRun
    {
        $version = $automation->currentVersion ?? AutomationVersion::findOrFail($automation->current_version_id);
        $trigger = collect($version->graph['steps'])->firstWhere('type', 'trigger');

        $run = DB::transaction(function () use ($automation, $contact, $payload, $record, $version, $trigger) {
            $run = AutomationRun::create([
                'user_id' => $automation->user_id,
                'automation_id' => $automation->id,
                'version_id' => $version->id,
                'contact_id' => $contact->id,
                'contact_event_id' => $record?->id,
                'status' => 'running',
                'current_step_key' => $trigger['key'],
                'context' => ['event' => $payload, 'wait_events' => (object) []],
                'started_at' => now(),
            ]);
            $automation->increment('runs_total');

            return $run;
        });

        $this->dispatch($run->id);

        return $run;
    }

    /** Execute a running run until it parks, ends or uses up its tick. */
    public function advance(int $runId): void
    {
        // Paused: leave the run `running` where it is; reap() picks it up
        // the moment the engine is resumed.
        if ($this->switch->paused()) {
            return;
        }

        $lock = Cache::lock("automation-run:{$runId}", 300);
        if (! $lock->get()) {
            return; // Someone else is on it; they will see any new state.
        }

        $continue = false;
        try {
            $run = AutomationRun::with(['version', 'automation', 'user'])->find($runId);
            if (! $run || $run->status !== 'running' || ! $run->version || ! $run->user) {
                return;
            }

            for ($i = 0; $i < self::STEPS_PER_TICK; $i++) {
                // cancel() is a plain conditional UPDATE from another process;
                // this loop holds the row in memory, so re-read the status
                // before every step or a cancelled run keeps mailing.
                if ($i > 0 && ! $this->stillRunning($run)) {
                    return;
                }

                $key = $run->current_step_key;
                $step = $key ? $run->version->step($key) : null;

                if (! $step) {
                    $this->finish($run, 'completed');

                    return;
                }

                $started = now();
                $claim = null;

                if ($step['type'] === 'send_email') {
                    // A send claimed by an earlier attempt that never wrote
                    // its outcome: the worker died (killed, timed out) while
                    // talking to the provider. The email may well have gone
                    // out, so it is never sent twice - recorded and skipped.
                    $stale = AutomationRunStep::where('run_id', $run->id)->where('step_key', $key)
                        ->where('status', 'sending')->latest('id')->first();
                    if ($stale) {
                        $stale->forceFill([
                            'status' => 'interrupted',
                            'error' => 'interrupted: the worker stopped while sending this email. It was not sent again, so it may or may not have been delivered.',
                            'completed_at' => now(),
                        ])->save();
                        Log::warning('Automation send interrupted; not resent', ['run' => $run->id, 'step' => $key]);

                        $run->current_step_key = $run->version->next($key, 'default');
                        $run->save();

                        continue;
                    }

                    // Claimed BEFORE the provider call, so a retry can tell.
                    $claim = AutomationRunStep::create([
                        'run_id' => $run->id, 'step_key' => $key, 'type' => $step['type'],
                        'status' => 'sending', 'started_at' => $started,
                    ]);
                }

                try {
                    $result = $this->execute($run, $step);
                } catch (\Throwable $e) {
                    Log::warning('Automation step crashed', ['run' => $run->id, 'step' => $key, 'error' => $e->getMessage()]);
                    $result = ['status' => 'failed', 'error' => 'internal_error'];
                }

                if ($result['status'] === 'waiting' && ! empty($result['retry'])) {
                    // Not sent (bulk waves, daily ceiling): park on THIS step;
                    // wakeBatch() runs it again at wake_at. No step row - the
                    // attempt that does send writes it.
                    $claim?->delete();
                    $this->transition($run, 'waiting', ['wake_at' => $result['wake_at'], 'waiting_for' => null]);

                    return;
                }

                if ($result['status'] === 'waiting') {
                    // Conditional, like cancel(): parking a run that was
                    // cancelled meanwhile would bring it back to life - the
                    // waker would pick it up at wake_at and carry on sending.
                    $parked = $this->transition($run, 'waiting', [
                        'wake_at' => $result['wake_at'] ?? null,
                        'waiting_for' => $result['waiting_for'] ?? null,
                    ]);

                    AutomationRunStep::create([
                        'run_id' => $run->id, 'step_key' => $key, 'type' => $step['type'],
                        'status' => $parked ? 'waiting' : 'skipped',
                        'output' => $result['output'] ?? null, 'started_at' => $started,
                        'completed_at' => $parked ? null : now(),
                        'error' => $parked ? null : 'run cancelled',
                    ]);

                    return;
                }

                $outcome = [
                    'status' => $result['status'], 'output' => $result['output'] ?? null,
                    'error' => $result['error'] ?? null, 'completed_at' => now(),
                ];
                if ($claim) {
                    $claim->forceFill($outcome)->save();
                } else {
                    AutomationRunStep::create(['run_id' => $run->id, 'step_key' => $key, 'type' => $step['type'], 'started_at' => $started] + $outcome);
                }

                if ($result['status'] === 'failed') {
                    $this->finish($run, 'failed', $result['error'] ?? 'failed');

                    return;
                }

                if (! empty($result['end'])) {
                    $this->finish($run, 'completed');

                    return;
                }

                $run->current_step_key = $run->version->next($key, $result['next'] ?? 'default');
                $run->save();
            }

            // Out of budget for this tick, not finished: continue in a new job.
            $continue = true;
        } finally {
            $lock->release();
        }

        // After the release, or a sync queue would find the lock still held.
        if ($continue) {
            $this->dispatch($runId);
        }
    }

    /**
     * Wake every run that is due, batch by batch, until none are left or
     * the time budget runs out (the scheduler runs this each minute under
     * withoutOverlapping, so the next tick carries on). One batch per tick
     * was a ceiling of 500 runs a minute - 10k contacts whose delay ended
     * together would have taken 20 minutes to move.
     */
    public function wake(int $batch = 500, int $budgetSeconds = 50): int
    {
        if ($this->switch->paused()) {
            return 0;
        }

        $deadline = microtime(true) + $budgetSeconds;
        $woken = 0;

        do {
            [$found, $moved] = $this->wakeBatch($batch);
            $woken += $moved;
        } while ($found === $batch && microtime(true) < $deadline);

        return $woken;
    }

    /**
     * Redispatch runs that are `running` but have gone quiet - their job is
     * gone. $olderThanMinutes = 0 takes every running run (used on resume
     * after a pause, when ALL of them are parked on purpose).
     */
    public function reap(int $olderThanMinutes = self::STUCK_AFTER_MINUTES, int $limit = 1000): int
    {
        if ($this->switch->paused()) {
            return 0;
        }

        $cutoff = now()->subMinutes($olderThanMinutes);
        $stale = AutomationRun::where('status', 'running')
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('updated_at')
            ->limit($limit)
            ->get(['id', 'updated_at']);

        $reaped = 0;
        foreach ($stale as $run) {
            // Claim by touching updated_at, so the next tick does not take it
            // again while the new job is still in the queue.
            $claimed = AutomationRun::whereKey($run->id)
                ->where('status', 'running')
                ->where('updated_at', $run->updated_at)
                ->update(['updated_at' => now()]);

            if ($claimed) {
                $this->dispatch($run->id);
                $reaped++;
            }
        }

        if ($reaped > 0) {
            Log::info('Automation runs redispatched', ['count' => $reaped, 'older_than_minutes' => $olderThanMinutes]);
        }

        return $reaped;
    }

    /** @return array{0: int, 1: int} [runs found, runs woken] */
    protected function wakeBatch(int $limit): array
    {
        $due = AutomationRun::with('version')
            ->where('status', 'waiting')
            ->whereNotNull('wake_at')
            ->where('wake_at', '<=', now())
            ->orderBy('wake_at')
            ->limit($limit)
            ->get();

        $woken = 0;
        foreach ($due as $run) {
            $step = $run->version?->step((string) $run->current_step_key);
            $type = $step['type'] ?? null;
            $edge = $type === 'wait_for_event' ? 'timeout' : 'default';
            // A send parked by the bulk waves or the daily ceiling runs again.
            $next = match (true) {
                ! $step => null,
                $type === 'send_email' => $step['key'],
                default => $run->version->next($step['key'], $edge),
            };

            $claimed = AutomationRun::whereKey($run->id)
                ->where('status', 'waiting')
                ->where('current_step_key', $run->current_step_key)
                ->where('wake_at', '<=', now())
                ->update([
                    'status' => 'running', 'wake_at' => null, 'waiting_for' => null,
                    'current_step_key' => $next, 'updated_at' => now(),
                ]);

            if ($claimed && $step) {
                if ($type !== 'send_email') {
                    $this->finishParkedStep($run, $step['key'], $type === 'wait_for_event' ? ['timed_out' => true] : null);
                }
                $this->dispatch($run->id);
                $woken++;
            }
        }

        return [$due->count(), $woken];
    }

    public function cancel(AutomationRun $run): bool
    {
        $done = AutomationRun::whereKey($run->id)
            ->whereIn('status', AutomationRun::ACTIVE)
            ->update(['status' => 'cancelled', 'wake_at' => null, 'waiting_for' => null, 'completed_at' => now(), 'updated_at' => now()]);

        if ($done) {
            AutomationRunStep::where('run_id', $run->id)->where('status', 'waiting')
                ->update(['status' => 'skipped', 'completed_at' => now(), 'error' => 'run cancelled']);
        }

        return (bool) $done;
    }

    // ------------------------------------------------------------- steps

    /**
     * @return array{status: string, next?: string, output?: array, error?: string, end?: bool, wake_at?: mixed, waiting_for?: string}
     */
    protected function execute(AutomationRun $run, array $step): array
    {
        $config = $step['config'] ?? [];
        $contact = $run->contact_id ? Contact::find($run->contact_id) : null;

        switch ($step['type']) {
            case 'trigger':
                return ['status' => 'completed', 'output' => ['event' => $run->automation?->trigger_event]];

            case 'delay':
                $seconds = Duration::seconds($config['duration'] ?? null) ?? 60;

                return ['status' => 'waiting', 'wake_at' => now()->addSeconds($seconds), 'output' => ['until' => now()->addSeconds($seconds)->toIso8601String()]];

            case 'wait_for_event':
                $seconds = Duration::seconds($config['timeout'] ?? null);

                return [
                    'status' => 'waiting',
                    'waiting_for' => $config['event_name'],
                    'wake_at' => $seconds ? now()->addSeconds($seconds) : null,
                    'output' => ['event' => $config['event_name']],
                ];

            case 'condition':
                $met = AutomationRules::evaluate($config, $this->contextFor($run, $contact));

                return ['status' => 'completed', 'next' => $met ? 'condition_met' : 'condition_not_met', 'output' => ['met' => $met]];

            case 'send_email':
                return $this->sendEmail($run, $config, $contact);

            case 'contact_update':
                return $this->updateContact($run, $config, $contact);

            case 'add_to_group':
            case 'remove_from_group':
                if (! $contact) {
                    return ['status' => 'skipped', 'error' => 'contact_missing'];
                }
                $group = $run->user->contactGroups()->find($config['group_id'] ?? 0);
                if (! $group) {
                    return ['status' => 'skipped', 'error' => 'group_missing'];
                }
                if ($step['type'] === 'add_to_group') {
                    DB::table('contact_group_members')->insertOrIgnore(['contact_id' => $contact->id, 'contact_group_id' => $group->id]);
                } else {
                    DB::table('contact_group_members')->where(['contact_id' => $contact->id, 'contact_group_id' => $group->id])->delete();
                }

                return ['status' => 'completed', 'output' => ['group_id' => $group->id]];

            case 'contact_delete':
                if ($contact) {
                    ContactUnsubscribe::rememberFor($contact);
                    $contact->delete();
                }

                return ['status' => $contact ? 'completed' : 'skipped', 'end' => true];

            case 'webhook':
                return $this->callWebhook($run, $step, $config, $contact);
        }

        return ['status' => 'failed', 'error' => 'unknown_step'];
    }

    protected function sendEmail(AutomationRun $run, array $config, ?Contact $contact): array
    {
        $user = $run->user;

        if (! $contact) {
            return ['status' => 'skipped', 'error' => 'contact_missing'];
        }
        // Like Resend: an unsubscribed contact skips every send step while
        // the rest of the flow (delays, conditions, updates) still runs.
        if (! $contact->isSubscribed()) {
            return ['status' => 'skipped', 'error' => 'unsubscribed'];
        }

        $quota = app(QuotaPolicy::class);
        $freeTier = $quota->brandsMarketingMail($user);
        $sandbox = SendCore::isSandboxAddress($contact->email);
        $sendCap = $sandbox ? null : $quota->marketingSendCap($user);
        if ($sendCap !== null && QuotaCounter::currentMarketingMonthCount($user) >= $sendCap) {
            return ['status' => 'failed', 'error' => 'Free plan monthly marketing send cap reached. Upgrade to continue.'];
        }

        $frontend = rtrim((string) config('app.frontend_url'), '/');
        $apiBase = rtrim((string) config('app.url'), '/');
        $unsubscribeUrl = "{$frontend}/unsubscribe/{$contact->unsubscribe_token}";
        $rendered = $this->render($config, $contact, $this->contextFor($run, $contact), $unsubscribeUrl, $freeTier);

        $payload = [
            'from' => $config['from'],
            'from_name' => $config['from_name'] ?? null,
            'to' => $contact->email,
            'subject' => $rendered['subject'],
            'html' => $rendered['html'],
            'reply_to' => $config['reply_to'] ?? null,
            'headers' => [
                'List-Unsubscribe' => "<{$apiBase}/api/unsubscribe/{$contact->unsubscribe_token}/one-click>",
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        ];

        $counted = null;
        $marketingKey = null;
        try {
            if ($sandbox) {
                // Sandbox mailboxes never reach SES; send() owns that path,
                // and it refuses List-Unsubscribe-Post as a customer header.
                // send() runs the bulk guard for the `automation` channel.
                unset($payload['headers']);
                $log = $this->core->send($user, $payload, 'automation');
            } else {
                $domain = $this->core->resolveVerifiedDomain($user, $config['from']);

                // Per-account daily ceiling: over it, the send waits for the
                // next day rather than failing the run.
                $counted = $this->countDailySend($user);
                if ($counted === false) {
                    return $this->retryAt(now()->addDay()->startOfDay()->addSeconds(random_int(0, 3600)), 'daily_cap');
                }

                // Same bulk guard as the API/SMTP/MCP doors (sendBroadcast
                // has none of its own): a blast from an account that is
                // neither proven nor fast lane goes out in waves. Fingerprint
                // the TEMPLATE subject: merge tags would make every
                // contact's subject look like a different message.
                $bulk = app(BulkGate::class)->admit($user, 'automation', (string) ($config['subject'] ?? ''), 1, $domain);
                if ($bulk !== null) {
                    $this->uncountDailySend($counted);

                    return $this->retryAt(now()->addSeconds(max(1, (int) $bulk['delay'])), BulkGate::VERDICT);
                }

                // Take the free-tier marketing unit BEFORE the send with one
                // conditional UPDATE, so concurrent runs cannot both take the
                // last unit (the check above is only a cheap early exit).
                if ($sendCap !== null) {
                    $marketingKey = QuotaCounter::reserveMarketingFor($user, $sendCap);
                    if ($marketingKey === null) {
                        $this->uncountDailySend($counted);

                        return ['status' => 'failed', 'error' => 'Free plan monthly marketing send cap reached. Upgrade to continue.'];
                    }
                }

                $log = $this->core->sendBroadcast($user, $domain, $payload, 'automation');
            }
        } catch (SendRejected $e) {
            $this->uncountDailySend($counted);
            if ($marketingKey !== null) {
                QuotaCounter::releaseMarketingFor($user, $marketingKey);
            }

            if ($e->reason === 'recipient_suppressed') {
                return ['status' => 'skipped', 'error' => 'suppressed'];
            }

            return ['status' => 'failed', 'error' => "{$e->reason}: {$e->getMessage()}"];
        }

        return ['status' => 'completed', 'output' => ['email_id' => $log->id, 'to' => $contact->email, 'subject' => $rendered['subject']]];
    }

    /**
     * Park a send step to run again at $at (it was not sent).
     *
     * @return array{status: string, retry: bool, wake_at: mixed, output: array}
     */
    protected function retryAt(\DateTimeInterface $at, string $reason): array
    {
        return ['status' => 'waiting', 'retry' => true, 'wake_at' => $at, 'output' => ['held' => $reason]];
    }

    /**
     * The account's automation-email ceiling for today: the larger of the
     * configured floor and its contact limit, or null for none.
     */
    public static function dailySendCap(User $user): ?int
    {
        $floor = (int) config('marketing.automation.daily_send_cap', 2000);

        return $floor > 0 ? max($floor, (int) $user->contact_limit) : null;
    }

    /**
     * Count one automation send against today's ceiling. Returns the cache
     * key it was counted under (null = no ceiling), or false when the
     * ceiling is reached - nothing is counted then.
     */
    protected function countDailySend(User $user): string|false|null
    {
        $cap = self::dailySendCap($user);
        if ($cap === null) {
            return null;
        }

        $key = "automation:sends:{$user->id}:".now()->toDateString();
        Cache::add($key, 0, 172800);

        if ((int) Cache::increment($key) <= $cap) {
            return $key;
        }

        Cache::decrement($key);
        if (Cache::add("automation:cap-alerted:{$user->id}:".now()->toDateString(), 1, 86400)) {
            Log::warning('Automation daily send ceiling reached; sends wait for tomorrow', ['user' => $user->id, 'cap' => $cap]);
        }

        return false;
    }

    protected function uncountDailySend(string|false|null $key): void
    {
        if (is_string($key)) {
            Cache::decrement($key);
        }
    }

    /**
     * Subject + HTML for one contact. {{event.x}}, {{contact.x}} and
     * {{wait_events.name.x}} are automation variables; the plain broadcast
     * tags ({{first_name|there}}, {{unsubscribe_url}}) keep working through
     * the shared BroadcastHtml path, so the footer rules are identical.
     *
     * @return array{subject: string, html: string}
     */
    public function render(array $config, ?Contact $contact, array $ctx, string $unsubscribeUrl, bool $freeTier): array
    {
        $vars = function (string $template, bool $html) use ($ctx): string {
            return (string) preg_replace_callback(
                '/\{\{\s*((?:event|contact|wait_events)\.[A-Za-z0-9_.:\-]{1,200})\s*(?:\|([^}]*))?\}\}/',
                function (array $m) use ($ctx, $html) {
                    $value = AutomationRules::resolve($m[1], $ctx);
                    $text = AutomationRules::found($value) && is_scalar($value) && $value !== ''
                        ? MergeTags::clean(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value)
                        : (isset($m[2]) ? trim($m[2]) : '');
                    // A value must never be read as another tag.
                    $text = str_replace(['{{', '}}'], ['{ {', '} }'], $text);

                    return $html && AutomationRules::found($value) ? e($text) : $text;
                },
                $template,
            );
        };

        $values = MergeTags::valuesFor($contact, $unsubscribeUrl);

        return [
            'subject' => MergeTags::render($vars($config['subject'] ?? '', false), $values, escapeHtml: false),
            'html' => BroadcastHtml::finalize($vars($config['html'] ?? '', true), $config['editor_mode'] ?? 'rich', $unsubscribeUrl, $freeTier, $values),
        ];
    }

    protected function updateContact(AutomationRun $run, array $config, ?Contact $contact): array
    {
        if (! $contact) {
            return ['status' => 'skipped', 'error' => 'contact_missing'];
        }

        $ctx = $this->contextFor($run, $contact);
        $value = function (mixed $v) use ($ctx) {
            if (is_array($v) && isset($v['var'])) {
                $r = AutomationRules::resolve($v['var'], $ctx);

                return AutomationRules::found($r) && (is_scalar($r) || $r === null) ? $r : null;
            }

            return $v;
        };

        $changed = [];
        foreach (['first_name', 'last_name'] as $f) {
            if (array_key_exists($f, $config)) {
                $contact->{$f} = mb_substr(MergeTags::clean((string) $value($config[$f])), 0, 255) ?: null;
                $changed[] = $f;
            }
        }

        if (! empty($config['properties'])) {
            $props = (array) ($contact->properties ?? []);
            foreach ($config['properties'] as $k => $v) {
                $props[$k] = $value($v);
            }
            $contact->properties = PropertyMap::sanitize(array_filter($props, fn ($v) => $v !== null && $v !== '')) ?: null;
            $changed[] = 'properties';
        }

        $contact->save();

        if (($config['unsubscribed'] ?? null) === true) {
            $contact->markUnsubscribed();
            $changed[] = 'unsubscribed';
        }

        return ['status' => 'completed', 'output' => ['updated' => $changed]];
    }

    protected function callWebhook(AutomationRun $run, array $step, array $config, ?Contact $contact): array
    {
        $body = (string) json_encode([
            'type' => 'automation.webhook',
            'automation_id' => $run->automation_id,
            'run_id' => $run->id,
            'step' => $step['key'],
            'contact' => $contact?->present(),
            'event' => (object) ($run->context['event'] ?? []),
            'wait_events' => (object) ($run->context['wait_events'] ?? []),
            'created_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $addresses = OutboundUrl::assertSafe($config['url'] ?? '');

            $headers = array_merge((array) ($config['headers'] ?? []), ['User-Agent' => 'Sendscape-Automations/1.0']);
            if (! empty($config['secret'])) {
                $headers += WebhookSignature::headers($config['secret'], $body, 'automation.webhook', "run_{$run->id}_{$step['key']}", $run->id);
            }

            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withOptions(OutboundUrl::pinned($config['url'], $addresses))
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post($config['url']);
        } catch (UnsafeUrl $e) {
            return ['status' => 'failed', 'error' => 'unsafe url: '.$e->getMessage()];
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 250)];
        }

        return $response->successful()
            ? ['status' => 'completed', 'output' => ['status_code' => $response->status()]]
            : ['status' => 'failed', 'error' => "HTTP {$response->status()}", 'output' => ['status_code' => $response->status()]];
    }

    // ----------------------------------------------------------- helpers

    /** {event, contact, wait_events} - what fields and variables read from. */
    public function contextFor(AutomationRun $run, ?Contact $contact): array
    {
        return [
            'event' => (array) ($run->context['event'] ?? []),
            'wait_events' => (array) ($run->context['wait_events'] ?? []),
            'contact' => $contact ? [
                'id' => $contact->id,
                'email' => $contact->email,
                'first_name' => $contact->first_name,
                'last_name' => $contact->last_name,
                'unsubscribed' => ! $contact->isSubscribed(),
                'properties' => (array) ($contact->properties ?? []),
            ] : [],
        ];
    }

    protected function finishParkedStep(AutomationRun $run, string $key, ?array $output): void
    {
        $row = AutomationRunStep::where('run_id', $run->id)->where('step_key', $key)->where('status', 'waiting')->latest('id')->first();
        $row?->forceFill([
            'status' => 'completed',
            'output' => $output ? array_merge((array) $row->output, $output) : $row->output,
            'completed_at' => now(),
        ])->save();
    }

    protected function finish(AutomationRun $run, string $status, ?string $error = null): void
    {
        // A cancel that landed mid-tick stays a cancel.
        $this->transition($run, $status, [
            'error' => $error,
            'wake_at' => null,
            'waiting_for' => null,
            'completed_at' => now(),
        ]);
    }

    protected function stillRunning(AutomationRun $run): bool
    {
        return AutomationRun::whereKey($run->id)->value('status') === 'running';
    }

    /**
     * Move a run out of `running` only if it still IS running, so a write from
     * this (stale) in-memory copy can never overwrite a concurrent cancel.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function transition(AutomationRun $run, string $status, array $attributes): bool
    {
        // Carry whatever a step changed in memory (context, current step) -
        // the old ->save() wrote it along with the status.
        $moved = AutomationRun::whereKey($run->id)->where('status', 'running')
            ->update(['status' => $status, 'updated_at' => now()] + $attributes + $run->getDirty());

        if ($moved) {
            $run->forceFill(['status' => $status] + $attributes)->syncOriginal();
        }

        return (bool) $moved;
    }

    protected function dispatch(int $runId): void
    {
        AdvanceAutomationRun::dispatch($runId)->afterCommit();
    }
}
