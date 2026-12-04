<?php

namespace App\Http\Controllers\Superadmin;

use App\Contracts\QuotaPolicy;
use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Mail\OperatorMessage;
use App\Models\AccountRestriction;
use App\Models\QuotaCounter;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Observers\RestrictionObserver;
use App\Services\AccountPurger;
use App\Services\EmailBans;
use App\Services\EmailVerification;
use App\Services\PlatformMailer;
use App\Services\SecurityAlerts;
use App\Services\SecurityLog;
use App\Services\SesClient;
use App\Services\SuppressionService;
use App\Services\UploadStorage;
use App\Support\QuotaTimezone;
use App\Support\SuspensionCategories;
use App\Support\Timezones;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $users = User::query()
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($qq) => $qq
                ->where('email', 'like', '%'.$request->string('search').'%')
                ->orWhere('name', 'like', '%'.$request->string('search').'%')))
            // Tabs follow the status pill's precedence (suspended > held > paused > active),
            // so every row lands in exactly one tab and shows the pill of that tab.
            ->when($request->string('status') == 'held', fn ($q) => $q->whereNotNull('held_at')->whereNull('suspended_at'))
            ->when($request->string('status') == 'paused', fn ($q) => $q->where('is_paused', true)->whereNull('suspended_at')->whereNull('held_at'))
            ->when($request->string('status') == 'suspended', fn ($q) => $q->whereNotNull('suspended_at'))
            ->when($request->string('status') == 'active', fn ($q) => $q->where('is_paused', false)->whereNull('suspended_at')->whereNull('held_at'))
            // Reputation reviews waiting on an operator (sending continues).
            ->when($request->string('status') == 'review', fn ($q) => $q->whereHas('restrictions', fn ($r) => $r
                ->where('type', AccountRestriction::REVIEW)->whereNull('lifted_at')))
            // Spam triage: signups that never entered their emailed code.
            ->when($request->string('status') == 'unverified', fn ($q) => $q->whereNull('email_verified_at'))
            // Abuse triage: every account that signed up from one address.
            ->when($request->filled('signup_ip'), fn ($q) => $q->where('signup_ip', $request->string('signup_ip')))
            // Acquisition: accounts by signup channel / platform (SignupAttribution).
            ->when($request->filled('channel'), fn ($q) => $request->string('channel') == 'unknown'
                ? $q->whereNull('signup_channel')
                : $q->where('signup_channel', $request->string('channel')))
            ->when($request->filled('platform'), fn ($q) => $q->where('signup_platform', $request->string('platform')))
            // ...and the accounts that share an address with anyone at all,
            // which is the view you want when you do not yet know the IP.
            ->when($request->boolean('shared_ip'), fn ($q) => $q->whereNotNull('signup_ip')
                ->whereIn('signup_ip', fn ($sub) => $sub->from('users')
                    ->select('signup_ip')
                    ->whereNotNull('signup_ip')
                    ->groupBy('signup_ip')
                    ->havingRaw('COUNT(*) > 1')))
            ->withCount(['domains', 'apiKeys', 'contacts', 'sendLogs' => fn ($q) => $q->sent()])
            ->withExists(['restrictions as under_review' => fn ($q) => $q
                ->where('type', AccountRestriction::REVIEW)->whereNull('lifted_at')])
            // How many accounts share this row's signup IP. One subselect for
            // the page.
            ->addSelect(['signup_ip_count' => User::query()
                ->selectRaw('COUNT(*)')
                ->from('users as peers')
                ->whereColumn('peers.signup_ip', 'users.signup_ip')
                ->whereNotNull('peers.signup_ip')])
            ->tap(fn ($q) => $this->applySort($q, $request))
            ->paginate($this->perPage($request, 25));

        // "Today" is in each account's own quota timezone, so the day key
        // differs per row: one query for the page's day counters, then each
        // row picks its own key. Monthly usage is billing-anchored per user
        // and only shown on the detail view.
        $keys = $users->getCollection()->mapWithKeys(fn (User $u) => [$u->id => QuotaCounter::dayKey(null, $u)]);
        $counts = QuotaCounter::query()
            ->whereIn('user_id', $keys->keys())
            ->where('period', 'day')
            ->whereIn('period_key', $keys->unique()->values())
            ->get(['user_id', 'period_key', 'count']);
        $users->getCollection()->each(fn (User $u) => $u->setAttribute('sends_today', (int) $counts
            ->first(fn ($c) => $c->user_id === $u->id && $c->period_key === $keys[$u->id])?->count));

        return response()->json($users->through(fn (User $u) => $this->presentRow($u)));
    }

    /**
     * Users-table column sort. Runs in SQL so it covers every page, not just
     * the rows on screen. An unknown column falls back to newest first, and
     * the id tie-break keeps rows from jumping between pages.
     */
    protected function applySort(Builder $query, Request $request): void
    {
        $dir = $request->string('dir') == 'asc' ? 'asc' : 'desc';

        match ((string) $request->string('sort')) {
            'name' => $query->orderByRaw("LOWER(users.name) {$dir}"),
            'source' => $query->orderByRaw("COALESCE(users.signup_channel, '') {$dir}"),
            'status' => $query->orderByRaw("CASE WHEN users.suspended_at IS NOT NULL THEN 3 WHEN users.held_at IS NOT NULL THEN 2 WHEN users.is_paused THEN 1 ELSE 0 END {$dir}"),
            'today' => $query->orderBy($this->sendsTodaySubquery(), $dir),
            'domains' => $query->orderBy('domains_count', $dir),
            'joined' => $query->orderBy('users.created_at', $dir),
            default => $query->orderByDesc('users.created_at'),
        };

        $query->orderByDesc('users.id');
    }

    /** Today's send count per row, each account on its own quota-timezone day. */
    private function sendsTodaySubquery(): QueryBuilder
    {
        $zones = User::query()->distinct()->pluck('quota_timezone');

        return QuotaCounter::query()
            ->selectRaw('COALESCE(SUM(quota_counters.count), 0)')
            ->whereColumn('quota_counters.user_id', 'users.id')
            ->where('quota_counters.period', 'day')
            ->where(function ($q) use ($zones) {
                foreach ($zones as $zone) {
                    $key = now()->setTimezone($zone ?: config('app.timezone'))->format('Y-m-d');
                    $q->orWhere(fn ($qq) => $qq
                        ->where('quota_counters.period_key', $key)
                        ->when($zone, fn ($z) => $z->where('users.quota_timezone', $zone), fn ($z) => $z->whereNull('users.quota_timezone')));
                }
            })
            ->toBase();
    }

    public function show(User $user, SesClient $ses): JsonResponse
    {
        return response()->json(['data' => $this->detail($user, $ses)]);
    }

    /** The account detail screen. Edition subclasses add their own panels. */
    protected function detail(User $user, SesClient $ses): array
    {
        $total = $user->sendLogs()->notSandbox()->sent()->count();
        $bounced = $user->sendLogs()->notSandbox()->hardBounced()->count();
        $complained = $user->sendLogs()->notSandbox()->where('status', 'complained')->count();

        return [
            'user' => $this->presentRow($user->loadCount(['domains', 'apiKeys', 'sendLogs' => fn ($q) => $q->sent()]))
                + ['billing_anchor_at' => $user->billing_anchor_at?->toDateString()],
            'storage' => app(UploadStorage::class)->usage($user),
            'quota' => [
                // Effective limits (incl. any QuotaPolicy boost) - matches
                // what SendCore enforces. Base limits stay in presentRow.
                'day' => ['used' => QuotaCounter::currentDayCount($user), 'limit' => $user->effectiveDailyLimit()],
                'month' => [
                    'used' => QuotaCounter::currentMonthCount($user),
                    'limit' => $user->effectiveMonthlyLimit(),
                    'resets_on' => QuotaCounter::monthResetsOn($user)->toDateString(),
                ],
            ],
            // Shows the operator why effective limits exceed the account's own.
            'voucher' => app(QuotaPolicy::class)->presentBoost($user),
            'reputation' => [
                'total' => $total,
                'bounce_rate' => $total ? round($bounced / $total, 4) : 0,
                'complaint_rate' => $total ? round($complained / $total, 4) : 0,
                'bounce_limit' => SuppressionService::BOUNCE_RATE_LIMIT,
                'complaint_limit' => SuppressionService::COMPLAINT_RATE_LIMIT,
            ],
            // Open reputation review (sending continues), with the
            // operator evidence. Null when none is open.
            'review' => $user->openReview()?->presentOperator(),
            // AWS's own per-tenant verdict (ENABLED/REINSTATED/DISABLED);
            // sending_status null = not configured or SES unreachable.
            'ses_tenant' => [
                'name' => $user->sesTenantName(),
                'configured_at' => $user->ses_tenant_at,
                'sending_status' => $user->ses_tenant_at
                    ? $ses->getTenantSendingStatus($user->sesTenantName())
                    : null,
                // Our stamp: TENANT = own SES suppression list, null = shared.
                'suppression_scope' => $user->ses_suppression_scope,
            ],
            'domains' => $user->domains()
                ->get(['id', 'domain', 'verification_status', 'sending_enabled', 'created_at']),
            'api_keys' => $user->apiKeys()
                ->get(['id', 'name', 'prefix', 'last_used_at', 'created_at']),
            'smtp_credentials_count' => $user->smtpCredentials()->count(),
            'suppressions_count' => $user->suppressions()->count(),
            'recent_sends' => $user->sendLogs()->latest()->limit(10)
                ->get(['id', 'to_address', 'subject', 'status', 'channel', 'created_at']),
        ];
    }

    /**
     * Sign-in history with IPs, operator-only. Read from the security_events
     * ledger (successful and failed sign-ins), so it covers the last 180 days
     * - security:prune drops older rows.
     */
    public function logins(Request $request, User $user): JsonResponse
    {
        $page = SecurityEvent::query()
            ->where('user_id', $user->id)
            ->whereIn('event', ['auth.login', 'auth.login_failed'])
            ->latest('id')
            ->paginate($this->perPage($request, 15));

        return response()->json($page->through(fn (SecurityEvent $e) => [
            'id' => $e->id,
            'event' => $e->event,
            'ip_address' => $e->ip_address,
            'user_agent' => $e->user_agent,
            'via' => $e->meta['via'] ?? null,
            'two_factor' => (bool) ($e->meta['two_factor'] ?? false),
            'created_at' => $e->created_at?->toIso8601String(),
        ]));
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate($this->updateRules());

        // A quota-zone move is its own audit row; today's count carries over.
        if (array_key_exists('quota_timezone', $data)) {
            $zone = $data['quota_timezone'];
            unset($data['quota_timezone']);

            if ($zone !== $user->quota_timezone) {
                $from = $user->quota_timezone;
                QuotaTimezone::assign($user, $zone);
                app(SecurityLog::class)->record('admin.quota_timezone_changed', $user, ['from' => $from, 'to' => $zone]);
            }

            if ($data === []) {
                return response()->json(['data' => $this->presentRow($user)]);
            }
        }

        // A rename is its own audit row, not a "limits changed" one.
        if (array_key_exists('name', $data)) {
            $name = trim($data['name']);
            unset($data['name']);

            if ($name !== '' && $name !== $user->name) {
                $from = $user->name;
                $user->forceFill(['name' => $name])->save();
                app(SecurityLog::class)->record('admin.renamed', $user, ['from' => $from, 'to' => $name]);
            }

            if ($data === []) {
                return response()->json(['data' => $this->presentRow($user)]);
            }
        }

        $auditExtra = $this->resolveLimits($data, $user);

        // Captured before the write so the audit row can show what moved.
        $before = array_intersect_key($user->getOriginal(), $data);

        // Operator-only columns are not mass-assignable (forceFill required).
        // SendCore reads these on every send, so enforcement is immediate.
        $user->forceFill($data + $this->sideWrites($data, $user))->save();

        // Visible to the CUSTOMER on their own activity feed: hiding that an
        // operator changed your limits is the wrong default for something
        // called a security log.
        app(SecurityLog::class)->record(
            $this->updateAuditEvent($data),
            $user,
            ['from' => $before, 'to' => $data] + $auditExtra,
        );

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /** @return array<string, mixed> validation rules for update() */
    protected function updateRules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            // The locked daily-quota zone; operators are the only way to move it.
            'quota_timezone' => ['sometimes', 'string', Rule::in(Timezones::all())],
            'daily_limit' => ['sometimes', 'integer', 'min:0'],
            'monthly_limit' => ['sometimes', 'integer', 'min:0'],
            'domain_limit' => ['sometimes', 'integer', 'min:1'],
            'seat_limit' => ['sometimes', 'integer', 'min:1'],
            'webhook_limit' => ['sometimes', 'integer', 'min:0'],
            'contact_limit' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * Turn the validated input into the columns to write. Core writes the
     * limits as sent. Returns extra audit context.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function resolveLimits(array &$data, User $user): array
    {
        return [];
    }

    /**
     * Columns written alongside $data but left out of the audit diff.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function sideWrites(array $data, User $user): array
    {
        return [];
    }

    /** @param  array<string, mixed>  $data */
    protected function updateAuditEvent(array $data): string
    {
        return 'admin.limits_changed';
    }

    /**
     * PATCH /superadmin/users/{user}/fast-lane - the account's API/SMTP sends
     * are accepted at once and delivered by the `fastlane` queue workers
     * (SendCore::FAST_LANE_QUEUE). Needs that worker service running, or the
     * mail waits as `queued`.
     */
    public function fastLane(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['fast_lane' => ['required', 'boolean']]);

        if ($data['fast_lane'] !== (bool) $user->fast_lane) {
            $user->forceFill(['fast_lane' => $data['fast_lane']])->save();
            app(SecurityLog::class)->record('admin.fast_lane_updated', $user, ['fast_lane' => $data['fast_lane']]);
        }

        return response()->json(['data' => $this->presentRow($user)]);
    }

    public function pause(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $user->forceFill(User::pauseAttributes($data['reason'], 'manual', [
            'by_user_id' => $request->user()?->id,
            'by_email' => $request->user()?->email,
        ]))->save();

        app(SecurityLog::class)->record('admin.user_paused', $user, ['reason' => $data['reason']]);

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /**
     * Close an open reputation review without pausing: the operator looked
     * and decided sending may carry on. Restarts the evidence clock, so the
     * same complaints cannot reopen it (SuppressionService::evidenceSince).
     */
    public function closeReview(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        $review = $user->openReview();
        if (! $review) {
            return response()->json(['error' => 'no_open_review', 'message' => 'This account has no open review.'], 404);
        }

        $review->forceFill([
            'lifted_at' => now(),
            'lifted_by' => $request->user()?->id,
            'lift_reason' => $data['note'] ?? 'Reviewed by Trust & Safety - no pause',
        ])->save();

        app(SecurityLog::class)->record('admin.review_closed', $user, ['note' => $data['note'] ?? null, 'restriction_id' => $review->id]);

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /**
     * A personal email in the operator's own words - a warning before a
     * pause, a heads-up, a request for information. Goes out through the
     * platform mailer (template account.operator_message) and is logged with
     * its full text, so there is a record of what the customer was told.
     */
    public function sendMessage(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
            'warning' => ['sometimes', 'boolean'],
        ]);

        $warning = (bool) ($data['warning'] ?? true);
        $sent = app(PlatformMailer::class)->send(
            $user,
            'account.operator_message',
            new OperatorMessage($user, $data['subject'], $data['message'], $warning),
        );

        if (! $sent) {
            return response()->json([
                'error' => 'not_sent',
                'message' => 'The email was not sent: the account is deleted or its address is on the platform suppression list.',
            ], 422);
        }

        app(SecurityLog::class)->record('admin.message_sent', $user, [
            'subject' => $data['subject'],
            'message' => $data['message'],
            'warning' => $warning,
            'by_email' => $request->user()?->email,
        ]);

        return response()->json(['data' => ['sent' => true]]);
    }

    public function unpause(User $user): JsonResponse
    {
        RestrictionObserver::liftingBecause('Lifted by Trust & Safety', fn () => $user->forceFill(User::unpauseAttributes())->save());

        app(SecurityLog::class)->record('admin.user_unpaused', $user);

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /**
     * Full lockout: no sign-in, no dashboard, no API key, no SMTP, no sends.
     * Separate from pause (the sending-only kill switch) - lifting one never
     * lifts the other. Every dashboard session ends immediately.
     */
    public function suspend(Request $request, User $user): JsonResponse
    {
        $this->refuseProtectedTarget($request, $user);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            // Optional for older callers; the dashboard always sends one.
            'category' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', SuspensionCategories::ALL)],
        ]);

        $category = $data['category'] ?? SuspensionCategories::OTHER;

        $user->forceFill(User::suspendAttributes($data['reason'], $category, ['by' => $request->user()->id]))->save();
        $user->tokens()->delete();

        app(SecurityLog::class)->record('admin.suspended', $user, ['reason' => $data['reason'], 'category' => $category]);

        return response()->json(['data' => $this->presentRow($user)]);
    }

    public function unsuspend(User $user): JsonResponse
    {
        RestrictionObserver::liftingBecause('Lifted by Trust & Safety', fn () => $user->forceFill(User::unsuspendAttributes())->save());

        app(SecurityLog::class)->record('admin.unsuspended', $user);

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /**
     * Release an account held at signup (SignupGuard) and send the verification
     * code it was never given. Rejecting one is the existing suspend or delete.
     */
    public function approve(User $user): JsonResponse
    {
        if ($user->isHeld()) {
            $user->forceFill(['held_at' => null, 'held_reason' => null])->save();

            app(SecurityLog::class)->record('admin.account_approved', $user);
            app(EmailVerification::class)->issue($user);
        }

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /**
     * Set a new password for the customer (support: locked out, mailbox gone).
     * Signs out every dashboard session, like a reset, and the customer is
     * always told - if this was not wanted, that email is the only thing that
     * says so.
     */
    public function setPassword(Request $request, User $user): JsonResponse
    {
        $this->refuseProtectedTarget($request, $user);

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user->forceFill(['password' => $data['password']])->save();
        $user->tokens()->delete();

        app(SecurityAlerts::class)->notify($user, 'security.password_changed');
        app(SecurityLog::class)->record('admin.password_changed', $user);

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /**
     * Email the customer a normal reset link - the gentler option, where the
     * operator never learns the new password.
     */
    public function sendPasswordReset(Request $request, User $user): JsonResponse
    {
        $this->refuseProtectedTarget($request, $user);

        if ($user->isPurged()) {
            return response()->json(['error' => 'purged', 'message' => 'This account has been deleted.'], 422);
        }

        $status = Password::sendResetLink(['email' => $user->email]);

        if ($status === Password::RESET_THROTTLED) {
            return response()->json([
                'error' => 'rate_limited',
                'message' => 'A reset link was sent moments ago. Try again in a minute.',
            ], 429);
        }

        app(SecurityLog::class)->record('admin.password_reset_sent', $user);

        return response()->json(['data' => ['sent' => $status === Password::RESET_LINK_SENT]]);
    }

    /**
     * Delete the account through the same AccountPurger as self-service
     * deletion, optionally banning the address first.
     *
     * The ban MUST be written before the purge: AccountPurger scrubs the
     * email off the row (tombstone) or deletes the row, so afterwards there
     * is nothing left to hash.
     */
    public function destroy(Request $request, User $user, AccountPurger $purger, EmailBans $bans): JsonResponse
    {
        $this->refuseProtectedTarget($request, $user);

        if ($user->isPurged()) {
            return response()->json(['error' => 'purged', 'message' => 'This account is already deleted.'], 422);
        }

        $data = $request->validate([
            'confirm_email' => ['required', 'string'],
            'ban' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if (mb_strtolower(trim($data['confirm_email'])) !== mb_strtolower($user->email)) {
            return response()->json([
                'error' => 'confirmation_mismatch',
                'message' => 'Type the account email exactly to confirm.',
            ], 422);
        }

        $id = $user->id;
        $hint = EmailBans::hint($user->email);
        $banned = false;

        if ($request->boolean('ban')) {
            $bans->ban($user->email, $data['reason'] ?? null, $request->user());
            $banned = true;
        }

        $purger->purge($user);

        // Subject null: the account's own ledger is gone with it. This row is
        // the operator audit trail - who deleted what, and whether it was banned.
        app(SecurityLog::class)->record('admin.user_deleted', null, [
            'user_id' => $id,
            'email' => $hint,
            'banned' => $banned,
            'reason' => $data['reason'] ?? null,
        ]);

        return response()->json(['data' => ['deleted' => true, 'banned' => $banned]]);
    }

    /**
     * Operators cannot lock out, delete or re-password another operator (or
     * themselves) from the panel - demote with `user:promote --demote` first.
     * One compromised operator session must not be able to take the others out.
     */
    protected function refuseProtectedTarget(Request $request, User $user): void
    {
        if ($user->is_superadmin || $user->id === $request->user()->id) {
            abort(response()->json([
                'error' => 'protected_account',
                'message' => 'Operator accounts cannot be changed from here. Demote it with user:promote --demote first.',
            ], 422));
        }
    }

    /**
     * Operator bypass for the verification gate (`verified.email` middleware,
     * which locks the whole dashboard until the emailed code is entered). For
     * the customer whose mailbox never got the code. Idempotent: an already-verified address keeps its original
     * timestamp, and the audit row is only written when something changed.
     */
    public function verifyEmail(User $user): JsonResponse
    {
        // Customer-visible on their activity feed, credited to support. Same
        // path as a code entry, so the pending code is cleared and the welcome
        // mail goes out exactly as if they had verified themselves.
        app(EmailVerification::class)->markVerified($user, 'admin.email_verified');

        return response()->json(['data' => $this->presentRow($user)]);
    }

    /**
     * The only serialization surface for admin views - keeps google_id,
     * password, and tokens out of responses.
     */
    protected function presentRow(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'avatar' => $user->avatar,
            'daily_limit' => $user->daily_limit,
            'monthly_limit' => $user->monthly_limit,
            'domain_limit' => $user->domain_limit,
            'seat_limit' => $user->seat_limit,
            'webhook_limit' => $user->webhook_limit,
            'contact_limit' => $user->contact_limit,
            'contacts_count' => $user->contacts_count ?? $user->contacts()->count(),
            'is_paused' => $user->is_paused,
            'under_review' => (bool) ($user->under_review ?? $user->openReview()),
            'paused_reason' => $user->paused_reason,
            'paused_at' => $user->paused_at?->toIso8601String(),
            'paused_source' => $user->paused_source,
            'paused_details' => $user->paused_details,
            'fast_lane' => (bool) $user->fast_lane,
            'suspended_at' => $user->suspended_at?->toIso8601String(),
            'suspended_reason' => $user->suspended_reason,
            'suspended_source' => $user->suspended_source,
            'suspended_details' => $user->suspended_details,
            'held_at' => $user->held_at?->toIso8601String(),
            'held_reason' => $user->held_reason,
            'is_purged' => $user->isPurged(),
            'is_superadmin' => (bool) $user->is_superadmin,
            'created_at' => $user->created_at,
            'signup_ip' => $user->signup_ip,
            'last_login_ip' => $user->last_login_ip,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'signup_channel' => $user->signup_channel,
            'signup_platform' => $user->signup_platform,
            'signup_attribution' => $user->signup_attribution,
            // Only present on the list query, which counts it in one subselect.
            'signup_ip_count' => isset($user->signup_ip_count) ? (int) $user->signup_ip_count : null,
            'domains_count' => $user->domains_count ?? null,
            'api_keys_count' => $user->api_keys_count ?? null,
            'send_logs_count' => $user->send_logs_count ?? null,
            'sends_today' => (int) ($user->sends_today ?? 0),
            'quota_timezone' => $user->quota_timezone,
            'country' => $user->country,
        ];
    }
}
