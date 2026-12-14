<?php

namespace App\Providers;

use App\Contracts\QuotaPolicy;
use App\Contracts\SendGuard;
use App\Contracts\SendPacing;
use App\Contracts\SignupGuard;
use App\Mail\Transport\MailTransport;
use App\Mail\Transport\SmtpTransport;
use App\Models\Domain;
use App\Models\Membership;
use App\Models\User;
use App\Observers\DomainExpiryObserver;
use App\Observers\RestrictionObserver;
use App\Services\SesClient;
use App\Services\WebhookDispatcher;
use App\Support\InstanceQuota;
use App\Support\Integrations;
use App\Support\NoSignupChecks;
use App\Support\OpenSendGuard;
use App\Support\Roles;
use App\Support\UnpacedSending;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per process: the dispatcher memoises each account's
        // endpoint set for a few seconds so a broadcast chunk does not run a
        // query per recipient.
        $this->app->singleton(WebhookDispatcher::class);
        // Holds the send plane's per-chunk buffer and AWS clients; scoped so
        // a queue worker starts every job with an empty buffer.
        $this->app->scoped(\App\Services\SendPlane::class);

        // Where customer email leaves from (config/mail_transport.php). The
        // SES driver resolves SesClient from the container, so anything bound
        // to SesClient (test fakes included) is what MailTransport hands out.
        $this->app->bind(MailTransport::class, fn ($app) => config('mail_transport.driver') === 'smtp'
            ? $app->make(SmtpTransport::class)
            : $app->make(SesClient::class));

        // Superadmin > Integrations entries an edition package adds.
        $this->app->singleton(Integrations::class);

        // Where sending allowances come from (config/quota.php here). If:
        // package providers register first, so an edition package that binds
        // its own policy (plans, in Cloud) keeps it.
        $this->app->singletonIf(QuotaPolicy::class, InstanceQuota::class);

        // Anti-abuse seams, open by default. Cloud binds its own first
        // (package providers register before this one).
        $this->app->bindIf(SendGuard::class, OpenSendGuard::class);
        $this->app->bindIf(SendPacing::class, UnpacedSending::class);
        $this->app->bindIf(SignupGuard::class, NoSignupChecks::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiters();

        // queue:monitor (routes/console.php) only raises an event. Log it as
        // a warning so the Slack channel sees a backlog before customers do.
        Event::listen(QueueBusy::class, function (QueueBusy $event) {
            Log::warning('queue: backlog above threshold', [
                'connection' => $event->connection,
                'queue' => $event->queue,
                'size' => $event->size,
            ]);
        });
        $this->configureAccountMacros();

        // Unverified domains carry a removal deadline (config/domains.php).
        Domain::observe(DomainExpiryObserver::class);
        // Every pause/suspension -> restriction row + reason email + appeal link.
        User::observe(RestrictionObserver::class);
    }

    /**
     * $request->account() alongside $request->user().
     *
     * Macros rather than a controller trait so the pair reads symmetrically
     * and works in middleware and form requests too.
     */
    protected function configureAccountMacros(): void
    {
        // Falls back to the authenticated user, so anything running OUTSIDE
        // the 'account' middleware - the public /v1 API, the SMTP relay, the
        // webhooks - keeps working unchanged. There, the API key's owner IS
        // the account.
        Request::macro('account', function (): ?User {
            return $this->attributes->get('account') ?? $this->user();
        });

        Request::macro('membership', function (): ?Membership {
            return $this->attributes->get('membership');
        });

        // No membership means no 'account' middleware ran, which means this is
        // the caller's own account - so they hold every ability on it.
        Request::macro('allows', function (string $ability): bool {
            return Roles::allows($this->membership()?->role ?? Roles::OWNER, $ability);
        });
    }

    /**
     * Named rate limiters referenced by `throttle:<name>` on the routes.
     *
     * These guard the shared SES account and the auth surface from brute force
     * and spam. Send volume is separately capped by the per-user quota; these
     * limits only stop hammering.
     */
    protected function configureRateLimiters(): void
    {
        // Dashboard login/register: per-email (stops targeted brute force) and
        // per-IP (stops spraying / mass account creation) at the same time.
        RateLimiter::for('auth', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('auth-email:'.$email),
                Limit::perMinute(20)->by('auth-ip:'.$request->ip()),
            ];
        });

        // Registration only. The `auth` limiter above cannot do this job: its
        // per-email bucket never fills during a signup flood, because every
        // attempt brings a fresh address - which left 20/min/IP, i.e. 28,800
        // accounts a day from one host. Signing up is a once-per-person act,
        // so the honest unit here is the hour, keyed on the IP alone.
        // Broadcast test sends: a real send to up to 3 arbitrary addresses, so
        // an hourly ceiling on top of the burst one. They also cost quota per
        // recipient (BroadcastController::test) - this only stops hammering.
        RateLimiter::for('broadcast-test', function (Request $request) {
            $key = (string) ($request->user()?->id ?? $request->ip());

            return [
                Limit::perMinute(6)->by('broadcast-test-min:'.$key),
                Limit::perHour(30)->by('broadcast-test-hour:'.$key),
            ];
        });

        // "Build with AI" - every call is a paid Claude request.
        RateLimiter::for('automation-ai', function (Request $request) {
            $key = (string) ($request->user()?->id ?? $request->ip());

            return [
                Limit::perMinute(3)->by('automation-ai-min:'.$key),
                Limit::perHour(20)->by('automation-ai-hour:'.$key),
            ];
        });

        RateLimiter::for('register', function (Request $request) {
            return [
                Limit::perHour((int) config('security.register_rate.per_hour'))
                    ->by('register-ip:'.$request->ip()),
                Limit::perDay((int) config('security.register_rate.per_day'))
                    ->by('register-ip-day:'.$request->ip()),
            ];
        });

        // The social sign-in pairs (Google, GitHub). The callback CREATES accounts, so leaving it
        // unthrottled made it the cheap way around the register limits. Looser
        // than `register` because the same route is how existing customers log
        // in, and a shared office IP does that all day.
        RateLimiter::for('oauth', function (Request $request) {
            return [
                Limit::perMinute(15)->by('oauth-ip:'.$request->ip()),
                Limit::perHour(60)->by('oauth-ip-hour:'.$request->ip()),
            ];
        });

        // Public customer send API flood cap (routes/public.php). 600/min is
        // 10 req/s, the same figure Resend documents; the daily/monthly quota
        // is the customer's real send cap, this only stops line-speed
        // hammering. Keyed per key owner (falls back to IP if somehow
        // unauthenticated).
        // Custom 429 body so it matches the {error, message} shape of the other
        // send errors (e.g. quota_exceeded) - one error contract for the API.
        // The Retry-After / X-RateLimit-* headers are preserved so a client
        // queue can self-pace.
        // One 429 body for every public-API limiter - one error contract.
        $apiLimited = function (Request $request, array $headers) {
            $retry = $headers['Retry-After'] ?? null;

            return response()->json([
                'error' => 'rate_limited',
                'message' => 'Too many requests - slow down'.($retry ? " and retry after {$retry}s." : '.'),
            ], 429, $headers);
        };

        RateLimiter::for('send', function (Request $request) use ($apiLimited) {
            return Limit::perMinute(600)
                ->by('send:'.($request->user()?->id ?? $request->ip()))
                ->response($apiLimited);
        });

        // Batch: each call is up to 100 sends, so far fewer calls per minute.
        RateLimiter::for('send-batch', function (Request $request) use ($apiLimited) {
            return Limit::perMinute(20)
                ->by('send-batch:'.($request->user()?->id ?? $request->ip()))
                ->response($apiLimited);
        });

        // Reads on /v1/emails: separate bucket so polling never eats send capacity.
        RateLimiter::for('emails-read', function (Request $request) use ($apiLimited) {
            return Limit::perMinute(300)
                ->by('emails-read:'.($request->user()?->id ?? $request->ip()))
                ->response($apiLimited);
        });

        // SNS webhook: a flood cap only (authenticity is checked by signature +
        // TopicArn inside the controller). Keyed by IP.
        // Invitations send mail to an address the caller chooses, so the
        // limit is per inviting user rather than per IP.
        RateLimiter::for('invite', function (Request $request) {
            return Limit::perMinute(10)->by('invite:'.($request->user()?->id ?: $request->ip()));
        });

        // 2FA challenge: per-challenge, so a leaked id cannot be walked, and
        // per-IP, so an attacker cannot spray challenges they minted
        // themselves. The hard five-attempt destroy lives in
        // TwoFactorChallenge - this only stops hammering.
        RateLimiter::for('two-factor', function (Request $request) {
            return [
                Limit::perMinute(5)->by('2fa:'.hash('sha256', (string) $request->input('challenge'))),
                Limit::perMinute(20)->by('2fa-ip:'.$request->ip()),
            ];
        });

        // Flood cap only - authenticity is the signature + TopicArn check in
        // SnsController. SNS gives up after a few retries, so a 429 here would
        // LOSE events; with Open/Click publishing a campaign is thousands of
        // messages an hour from a handful of AWS IPs.
        RateLimiter::for('sns', function (Request $request) {
            return Limit::perMinute(3000)->by('sns-ip:'.$request->ip());
        });

        // Avatar upload: each request carries a ~30KB base64 body - cap per user.
        RateLimiter::for('avatar', function (Request $request) {
            return Limit::perMinute(10)->by('avatar:'.($request->user()?->id ?? $request->ip()));
        });

        // Public unsubscribe: token-guessing rail. Generous enough for mail
        // providers batching one-click POSTs from shared IPs.
        RateLimiter::for('unsubscribe', function (Request $request) {
            return Limit::perMinute(30)->by('unsubscribe-ip:'.$request->ip());
        });
    }
}
