<?php

namespace App\Http\Controllers;

use App\Models\McpConnection;
use App\Models\Membership;
use App\Models\User;
use App\Services\SecurityAlerts;
use App\Services\SecurityLog;
use App\Support\DashboardUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The browser half of the MCP OAuth flow, on the API host.
 *
 * Passport's /oauth/authorize needs a server-side session on THIS host, but
 * signing in to Sendscape happens in the SPA (password, Google, 2FA, email
 * verification - none of which should be rebuilt here). So:
 *
 *   1. Passport bounces a signed-out person to `login` (below), which puts
 *      a random nonce in THIS browser's API-host session and sends them to
 *      the SPA's /oauth/continue?n=<nonce>.
 *   2. The SPA, holding a dashboard token, asks for a one-time handoff URL
 *      bound to that nonce (McpConnectionController::handoff) and follows it.
 *   3. `handoff` signs the web session in - only if the browser's session
 *      holds the same nonce - and returns them to the consent screen.
 *
 * The nonce is what stops login CSRF: a handoff link minted by someone else
 * (for THEIR account) is useless in a victim's browser, whose session never
 * held that nonce, so nobody can be silently signed in as another account.
 *   4. The consent screen posts to `approve`, which records the account they
 *      picked and then hands over to Passport's own approve controller.
 */
class McpOAuthController extends Controller
{
    public const HANDOFF_PREFIX = 'mcp-handoff:';

    public const HANDOFF_TTL_SECONDS = 120;

    public const NONCE_SESSION_KEY = 'mcp_handoff_nonce';

    public function login(Request $request): RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->intended(route('mcp.oauth.done'));
        }

        $nonce = Str::random(40);
        $request->session()->put(self::NONCE_SESSION_KEY, $nonce);

        return redirect()->away(DashboardUrl::public('oauth/continue?n='.$nonce));
    }

    public function handoff(Request $request, string $code): RedirectResponse|Response
    {
        // pull() = single use: a code seen in a log or history is already spent.
        $handoff = Cache::pull(self::HANDOFF_PREFIX.hash('sha256', $code));
        $nonce = (string) $request->session()->pull(self::NONCE_SESSION_KEY, '');

        // Bound to the browser that started the flow (see the class comment).
        $bound = is_array($handoff) && $nonce !== '' && hash_equals((string) $handoff['nonce'], hash('sha256', $nonce));
        $user = $bound ? User::find($handoff['user_id']) : null;

        if (! $user || $user->isPurged() || $user->isSuspended()) {
            return response()->view('oauth.expired', status: 410);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('mcp.oauth.done'));
    }

    public function approve(Request $request, SecurityAlerts $alerts, SecurityLog $log): Response
    {
        $data = $request->validate([
            'auth_token' => ['required', 'string'],
            'account' => ['required', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user('web');

        // A web session that outlived an account deletion must not connect a
        // new assistant to the tombstone.
        if ($user->isPurged()) {
            abort(403, 'This account has been deleted.');
        }

        $authRequest = $request->session()->get('authRequest');

        // Passport re-checks the token when it pulls the request; this is only
        // so we never record a connection for a request that will be refused.
        if (! $authRequest instanceof AuthorizationRequestInterface
            || $request->session()->get('authToken') !== $data['auth_token']) {
            abort(400, 'This authorization request has expired. Start the connection again from your AI assistant.');
        }

        $account = collect(self::accountsFor($user))->firstWhere('id', (int) $data['account']);

        if (! $account) {
            return back()->withErrors(['account' => 'You do not have access to that account.']);
        }

        $client = $authRequest->getClient();

        // Keyed by (client, person): a client id is public, so it alone must
        // never decide whose connection this is.
        McpConnection::updateOrCreate(
            ['oauth_client_id' => $client->getIdentifier(), 'user_id' => $user->id],
            [
                'account_user_id' => $account['id'],
                'client_name' => mb_substr((string) $client->getName(), 0, 255) ?: null,
            ],
        );

        $alerts->notify($user, 'security.mcp_connected', $client->getName() ?: null);
        $log->record('mcp.connected', $user, [
            'client' => $client->getName(),
            'account_user_id' => $account['id'],
        ], $user);

        return app()->call([app(ApproveAuthorizationController::class), 'approve']);
    }

    /**
     * Where the consent screen says the authorization code will go, so a
     * client that named itself "Claude" but redirects elsewhere is visible.
     * The requested redirect_uri (Passport has already matched it against
     * the client's registered list), else the client's only registered one.
     * `local` = loopback http or a native app scheme: an app on this device.
     *
     * @return array{display:string, local:bool}
     */
    public static function redirectTarget(Request $request, mixed $client): array
    {
        $authRequest = $request->session()->get('authRequest');
        $uri = $authRequest instanceof AuthorizationRequestInterface ? (string) $authRequest->getRedirectUri() : '';

        if ($uri === '') {
            $uri = (string) (collect($client->redirect_uris ?? [])->first() ?? '');
        }

        $parts = parse_url($uri) ?: [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');

        if ($host === '') {
            return ['display' => mb_substr($uri, 0, 200) ?: 'an unknown address', 'local' => false];
        }

        $local = ! in_array($scheme, ['http', 'https'], true)
            || in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        $prefix = in_array($scheme, ['http', 'https'], true) ? '' : $scheme.'://';

        return ['display' => mb_substr($prefix.$host.$port.$path, 0, 200), 'local' => $local];
    }

    /**
     * Accounts this person may connect an assistant to: their own, plus every
     * account they are an active member of (and that is still live). Own
     * account first, so it is the default pick.
     *
     * @return list<array{id:int, name:string, role:string}>
     */
    public static function accountsFor(User $user): array
    {
        $own = [[
            'id' => $user->id,
            'name' => (string) $user->name,
            'role' => Membership::ownerFor($user)->role,
        ]];

        $shared = Membership::query()
            ->with('account')
            ->where('member_user_id', $user->id)
            ->where('account_user_id', '!=', $user->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->get()
            ->filter(fn (Membership $m) => $m->account && ! $m->account->isPurged() && ! $m->account->isSuspended())
            ->map(fn (Membership $m) => [
                'id' => $m->account->id,
                'name' => (string) $m->account->name,
                'role' => $m->role,
            ])
            ->values()
            ->all();

        return [...$own, ...$shared];
    }
}
