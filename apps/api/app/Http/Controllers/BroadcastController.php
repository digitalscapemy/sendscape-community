<?php

namespace App\Http\Controllers;

use App\Contracts\QuotaPolicy;
use App\Contracts\SendGuard;
use App\Exceptions\SendRejected;
use App\Http\Controllers\Concerns\PerPage;
use App\Jobs\PrepareBroadcast;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\QuotaCounter;
use App\Models\User;
use App\Services\SendCore;
use App\Support\BroadcastHtml;
use App\Support\BroadcastPreflight;
use App\Support\MergeTags;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class BroadcastController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $broadcasts = $request->account()->broadcasts()
            ->with('groups:id')
            ->latest()->latest('id')
            ->paginate($this->perPage($request, 20))
            ->through(fn ($b) => $b->present());

        return response()->json($broadcasts);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $broadcast = $request->account()->broadcasts()->create($data['attributes']);
        $broadcast->groups()->sync($data['group_ids']);

        return response()->json(['data' => $broadcast->load('groups')->present()], 201);
    }

    public function show(Request $request, Broadcast $broadcast): JsonResponse
    {
        abort_unless($broadcast->user_id === $request->account()->id, 404);

        $payload = $broadcast->load('groups')->present();
        $payload['audience_count'] = $broadcast->canBeTested() ? $broadcast->audienceQuery()->count() : null;

        return response()->json(['data' => $payload]);
    }

    public function update(Request $request, Broadcast $broadcast): JsonResponse
    {
        abort_unless($broadcast->user_id === $request->account()->id, 404);
        abort_unless($broadcast->isDraft(), 409, $broadcast->isScheduled() ? 'Cancel the schedule first.' : 'Only drafts can be edited.');

        $data = $this->validated($request);

        $broadcast->update($data['attributes']);
        // A PATCH that doesn't mention group_ids must not wipe the selection.
        if ($request->has('group_ids')) {
            $broadcast->groups()->sync($data['group_ids']);
        }

        return response()->json(['data' => $broadcast->load('groups')->present()]);
    }

    public function destroy(Request $request, Broadcast $broadcast): JsonResponse
    {
        abort_unless($broadcast->user_id === $request->account()->id, 404);
        abort_unless($broadcast->isDraft(), 409, $broadcast->isScheduled() ? 'Cancel the schedule first.' : 'Only drafts can be deleted.');

        $broadcast->delete();

        return response()->json(['data' => true]);
    }

    /** Scheduling window: not sooner than this many minutes, not later than this many days. */
    public const SCHEDULE_MIN_MINUTES = 5;

    public const SCHEDULE_MAX_DAYS = 30;

    /**
     * Send now, or - with `scheduled_at` + `timezone` - park the broadcast as
     * `scheduled` for broadcasts:dispatch-scheduled to start on the minute.
     * Every rail runs at the click either way (BroadcastPreflight) and runs
     * AGAIN when the schedule fires, because a domain can be disabled or an
     * account paused in between.
     *
     * The wall-clock time is converted exactly once, here, from the zone the
     * form said it was in; what is stored is an app-timezone instant like
     * every other datetime, so a later change of users.timezone never moves
     * a schedule.
     */
    public function send(Request $request, SendCore $core, Broadcast $broadcast): JsonResponse
    {
        $user = $request->account();

        abort_unless($broadcast->user_id === $user->id, 404);
        abort_unless($broadcast->isDraft(), 409, $broadcast->isScheduled() ? 'This broadcast is already scheduled. Cancel the schedule first.' : 'This broadcast was already sent.');

        $data = $request->validate([
            'scheduled_at' => ['nullable', 'string', 'date_format:Y-m-d\TH:i'],
            'timezone' => ['nullable', 'string', 'required_with:scheduled_at', Rule::in(Timezones::all())],
        ]);

        $at = null;
        if (! empty($data['scheduled_at'])) {
            // '!' zeroes the fields the format does not mention (seconds), or
            // createFromFormat would borrow them from the current time.
            $at = Carbon::createFromFormat('!Y-m-d\TH:i', $data['scheduled_at'], $data['timezone'])
                ->setTimezone(config('app.timezone'));

            if ($at->lt(now()->addMinutes(self::SCHEDULE_MIN_MINUTES))) {
                return response()->json(['message' => 'Schedule at least '.self::SCHEDULE_MIN_MINUTES.' minutes from now.'], 422);
            }
            if ($at->gt(now()->addDays(self::SCHEDULE_MAX_DAYS))) {
                return response()->json(['message' => 'Schedule within the next '.self::SCHEDULE_MAX_DAYS.' days.'], 422);
            }
        }

        $pre = BroadcastPreflight::run($user, $broadcast, $core);
        if (! $pre->ok) {
            return response()->json(['message' => $pre->message], $pre->status);
        }

        if ($at) {
            $broadcast->forceFill(['status' => 'scheduled', 'scheduled_at' => $at, 'domain_id' => $pre->domain->id, 'error' => null])->save();

            return response()->json(['data' => $broadcast->fresh()->load('groups')->present()]);
        }

        $broadcast->forceFill(['status' => 'sending', 'domain_id' => $pre->domain->id, 'error' => null, 'started_at' => now()])->save();

        PrepareBroadcast::dispatch($broadcast->id);

        return response()->json(['data' => $broadcast->fresh()->present()]);
    }

    /** A scheduled broadcast goes back to being an editable draft. */
    public function cancel(Request $request, Broadcast $broadcast): JsonResponse
    {
        abort_unless($broadcast->user_id === $request->account()->id, 404);
        abort_unless($broadcast->isScheduled(), 409, 'Only scheduled broadcasts can be cancelled.');

        $broadcast->forceFill(['status' => 'draft', 'scheduled_at' => null, 'domain_id' => null])->save();

        return response()->json(['data' => $broadcast->fresh()->load('groups')->present()]);
    }

    /**
     * The exact subject + HTML one recipient would get, for the compose
     * page. Sample = the given contact, else the first audience contact,
     * else nobody (fallbacks only). The sample's real unsubscribe token is
     * fine HERE - the viewer already sees contacts and nothing is mailed.
     */
    public function preview(Request $request, Broadcast $broadcast): JsonResponse
    {
        $user = $request->account();
        abort_unless($broadcast->user_id === $user->id, 404);

        $data = $request->validate(['contact_id' => ['nullable', 'integer']]);
        $sample = $this->sampleContact($user, $broadcast, $data['contact_id'] ?? null);

        $url = rtrim(config('app.frontend_url'), '/').'/unsubscribe/'.($sample?->unsubscribe_token ?? BroadcastHtml::TEST_UNSUBSCRIBE_TOKEN);
        $rendered = $broadcast->renderFor($sample, $url, app(QuotaPolicy::class)->brandsMarketingMail($user));

        $known = array_merge(MergeTags::BUILT_INS, $sample ? array_keys(MergeTags::valuesFor($sample, $url)) : Contact::propertyKeysFor($user));
        $unknown = array_values(array_diff(MergeTags::tags(($broadcast->subject ?? '').' '.($broadcast->html ?? '')), $known));

        return response()->json(['data' => [
            'subject' => $rendered['subject'],
            'html' => $rendered['html'],
            'sample' => $sample ? ['id' => $sample->id, 'email' => $sample->email] : null,
            'unknown_tags' => $unknown,
        ]]);
    }

    /**
     * A real send of the rendered broadcast to up to three addresses (the
     * account owner by default), through the customer's own verified domain
     * and tenant - a render test that proves DKIM and the template, not a
     * platform mail. Deliberately skipped: the contact cap, the audience
     * check and the free-tier cap (no recipient row, no mkt_month count).
     * The unsubscribe link is inert (TEST_UNSUBSCRIBE_TOKEN) even when a
     * sample contact supplied the merge values, and there is no
     * List-Unsubscribe header for the same reason.
     */
    public function test(Request $request, SendCore $core, Broadcast $broadcast): JsonResponse
    {
        $user = $request->account();
        abort_unless($broadcast->user_id === $user->id, 404);
        abort_unless($broadcast->canBeTested(), 409, 'Only drafts and scheduled broadcasts can be tested.');

        if (! $user->isActive()) {
            return response()->json(['message' => 'Your account is paused. Contact support.'], 403);
        }
        if ($missing = BroadcastPreflight::composableError($broadcast)) {
            return response()->json(['message' => $missing], 422);
        }

        $data = $request->validate([
            'to' => ['nullable', 'array', 'max:3'],
            'to.*' => ['required', 'email', 'max:255'],
            'contact_id' => ['nullable', 'integer'],
        ]);

        try {
            $domain = $core->resolveVerifiedDomain($user, $broadcast->from_address);
        } catch (SendRejected $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $sample = $this->sampleContact($user, $broadcast, $data['contact_id'] ?? null);
        $url = rtrim(config('app.frontend_url'), '/').'/unsubscribe/'.BroadcastHtml::TEST_UNSUBSCRIBE_TOKEN;
        $rendered = $broadcast->renderFor($sample, $url, app(QuotaPolicy::class)->brandsMarketingMail($user));

        // The fan-out path only re-checks the sender, so a test send gets the
        // full anti-phishing scan here, once, on what the tester will receive.
        try {
            app(SendGuard::class)->assertSendable($user, $broadcast->from_address, $broadcast->from_name, $rendered['subject'], $rendered['html'], null, ['channel' => 'broadcast_test', 'broadcast_id' => $broadcast->id]);
        } catch (SendRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }

        $recipients = array_values(array_unique(array_map(fn ($a) => strtolower(trim($a)), $data['to'] ?? [$user->email])));

        // A test is real mail to addresses the customer chose, so it draws on
        // the TRANSACTIONAL quota, one unit per recipient, like any send.
        // Without this it was an uncounted side door (3 x 6/min, ~25k/day).
        $reservedAt = now();
        try {
            QuotaCounter::reserve($user, $user->effectiveDailyLimit(), $user->effectiveMonthlyLimit(), count($recipients));
        } catch (SendRejected $e) {
            return response()->json([
                'error' => $e->reason,
                'message' => 'Test sends count against your sending quota, and it is used up. '.$e->getMessage(),
            ], 429);
        }

        $sent = [];
        $failed = [];
        foreach ($recipients as $to) {
            try {
                $core->sendBroadcast($user, $domain, [
                    'from' => $broadcast->from_address,
                    'from_name' => $broadcast->from_name,
                    'to' => $to,
                    'subject' => '[TEST] '.$rendered['subject'],
                    'html' => $rendered['html'],
                    'reply_to' => $broadcast->reply_to,
                ]);
                $sent[] = $to;
            } catch (SendRejected $e) {
                $failed[] = ['to' => $to, 'message' => $e->getMessage()];
            }
        }

        // Hand back the units for addresses that never went out.
        if ($failed) {
            QuotaCounter::release($user, count($failed), $reservedAt);
        }

        return response()->json(['data' => ['sent' => $sent, 'failed' => $failed]]);
    }

    public function recipients(Request $request, Broadcast $broadcast): JsonResponse
    {
        abort_unless($broadcast->user_id === $request->account()->id, 404);

        $recipients = $broadcast->recipients()
            ->with('sendLog:id,status,error')
            ->when($request->filled('status'), function ($q) use ($request) {
                $status = $request->string('status');
                // Merged-status filter: delivery statuses live on the send log.
                if (in_array((string) $status, ['pending', 'failed', 'skipped'], true)) {
                    $q->where('status', $status);
                } else {
                    $q->whereHas('sendLog', fn ($s) => $s->where('status', $status));
                }
            })
            ->orderBy('id')
            ->paginate($this->perPage($request, 50))
            ->through(fn ($r) => $r->present());

        return response()->json($recipients);
    }

    /**
     * Live audience count for the compose screen - the same builder the send
     * uses (Broadcast::audienceFor).
     */
    public function audienceCount(Request $request): JsonResponse
    {
        $user = $request->account();
        $data = $request->validate([
            'audience_type' => ['required', Rule::in(['all', 'groups', 'segment'])],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['integer'],
            'segment_id' => ['nullable', 'integer'],
        ]);

        $groupIds = $user->contactGroups()->whereIn('id', $data['group_ids'] ?? [])->pluck('id')->all();
        $segment = isset($data['segment_id']) ? $user->contactSegments()->find($data['segment_id']) : null;

        return response()->json(['data' => ['count' => Broadcast::audienceFor($user, $data['audience_type'], $groupIds, $segment)->count()]]);
    }

    /** The contact whose values a preview/test renders with; a foreign id is a 404 like everything else. */
    protected function sampleContact(User $user, Broadcast $broadcast, ?int $contactId): ?Contact
    {
        if ($contactId !== null) {
            return $user->contacts()->findOrFail($contactId);
        }

        return $broadcast->audienceQuery()->orderBy('contacts.id')->first();
    }

    /**
     * @return array{attributes: array, group_ids: array}
     */
    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'from_address' => ['nullable', 'email', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:100'],
            'reply_to' => ['nullable', 'email', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'html' => ['nullable', 'string', 'max:512000'],
            'editor_mode' => ['nullable', Rule::in(['rich', 'html'])],
            'audience_type' => ['nullable', Rule::in(['all', 'groups', 'segment'])],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['integer'],
            'segment_id' => ['nullable', 'integer'],
        ]);

        $groupIds = $request->account()->contactGroups()
            ->whereIn('id', $data['group_ids'] ?? [])
            ->pluck('id')->all();

        // Cross-tenant rail, same as group ids: a segment the account does
        // not own is dropped to null, never 403ed.
        if (array_key_exists('segment_id', $data)) {
            $data['segment_id'] = $data['segment_id'] === null ? null
                : $request->account()->contactSegments()->whereKey($data['segment_id'])->value('id');
        }

        unset($data['group_ids']);

        return ['attributes' => $data, 'group_ids' => $groupIds];
    }
}
