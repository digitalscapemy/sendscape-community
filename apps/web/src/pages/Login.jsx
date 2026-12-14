import { useEffect, useState } from 'react'
import { Link, Navigate, useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { dash } from '../lib/paths'
import TwoFactorChallengeForm from '../components/TwoFactorChallengeForm'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { edition } from '../edition'
import { Button, Checkbox, Field, Input, PasswordInput } from '../components/ui'
import Logo from '../components/Logo'
import { SUPPORT_EMAIL } from '../lib/snippets'
import { safeNext } from '../lib/safeRedirect'

/**
 * The public auth capabilities, fetched once per mount.
 *
 * Which social sign-ins are offered (Google, GitHub) defaults to false, so a
 * button pops in only once confirmed; a failed request just degrades to
 * email-only login.
 *
 * Turnstile's site key is served rather than baked into the bundle, so
 * rotating it is a backend env change and not a rebuild. A null key means the
 * check is switched off and the register form renders no widget.
 */
export function useAuthConfig() {
  const [config, setConfig] = useState({ google: false, github: false, turnstileSiteKey: null, signups: true })

  useEffect(() => {
    api
      .get('/auth/config')
      .then((r) =>
        setConfig({
          google: Boolean(r.data.google),
          github: Boolean(r.data.github),
          turnstileSiteKey: r.data.turnstile_site_key ?? null,
          signups: r.data.signups !== false,
        })
      )
      .catch(() => {})
  }, [])

  return config
}

const SOCIAL_NONCE_KEY = 'socialNonce'

function randomNonce() {
  const bytes = new Uint8Array(32)
  crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

/**
 * The nonce this tab started a social sign-in with, read once. AuthCallback
 * sends it with the one-time code; a code from someone else's flow (login
 * CSRF) does not match it and is refused.
 */
export function takeSocialNonce() {
  try {
    const nonce = sessionStorage.getItem(SOCIAL_NONCE_KEY)
    sessionStorage.removeItem(SOCIAL_NONCE_KEY)
    return nonce
  } catch {
    return null
  }
}

/**
 * Start a social sign-in. The backend answers with the provider's consent URL;
 * anything to carry through the round trip (referral, promo) goes in `params`
 * and comes back encrypted in the OAuth state, together with the hash of a
 * nonce kept in this tab's sessionStorage.
 */
export async function startSocialSignIn(provider, params) {
  const nonce = randomNonce()
  // Throws when storage is blocked - better a visible failure here than a
  // round trip to the provider that can never be completed.
  sessionStorage.setItem(SOCIAL_NONCE_KEY, nonce)

  // Where the visitor came from rides in the OAuth state, so a brand-new
  // Google/GitHub account is attributed like a form signup.
  const extra = edition.socialParams(params?.intent)
  const query = { ...(params || {}), ...extra, nonce }
  const { data } = await api.get(`/auth/${provider}/redirect`, { params: query })
  window.location.href = data.url
}

// Everything SocialAuthController can bounce back with. Anything not listed
// renders no banner rather than an empty red box - and email-in-use had no
// message at all before, so that bounce arrived silently.
const SOCIAL_ERRORS = {
  'google-unavailable': 'Google sign-in is currently unavailable. Use your email and password.',
  'github-unavailable': 'GitHub sign-in is currently unavailable. Use your email and password.',
  // GitHub only shares a verified primary address; without one there is
  // nothing to create the account on.
  'email-missing':
    'Your GitHub account has no verified email address. Verify one on GitHub, or sign up with email instead.',
  'email-in-use': 'An account already uses that email. Sign in with your password instead.',
  // Google reported the address as unverified - nothing safe to match on.
  'email-unverified':
    'Your Google account email is not verified. Verify it with Google, or sign in with your email and password.',
  // The OAuth state was missing, forged or older than 15 minutes.
  'session-expired': 'That sign-in took too long or was started elsewhere. Please try again.',
  'signups-closed': 'Signups are closed on this instance. Ask an administrator for an invitation.',
  'email-not-accepted': 'That email provider is not accepted. Please use a permanent address.',
  'account-paused': `This account is paused. Contact ${SUPPORT_EMAIL}.`,
  // Also where api.js lands a session that was suspended while it was open.
  'account-suspended': `This account has been suspended. Contact ${SUPPORT_EMAIL}.`,
  'account-banned': `This email address cannot be used to create an account. Contact ${SUPPORT_EMAIL}.`,
}

// Where to land after signing in: safeNext() (lib/safeRedirect) honours only
// same-origin paths, so ?next= cannot be turned into an open redirect.
// With no ?next=, null means "send them to their own dashboard".

export default function Login() {
  const { user, login, adoptSession } = useAuth()
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const location = useLocation()
  const next = safeNext(searchParams.get('next'))
  const { google: googleEnabled, github: githubEnabled } = useAuthConfig()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [remember, setRemember] = useState(false)
  const [error, setError] = useState(SOCIAL_ERRORS[searchParams.get('error')] ?? '')
  const [busy, setBusy] = useState(false)
  // Held in state only - a challenge is good for five minutes.
  const [challenge, setChallenge] = useState(null)

  if (user) return <Navigate to={next ?? dash(user)} replace />

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const result = await login(email, password, remember)

      if (result.two_factor) {
        setChallenge(result.challenge)
        return
      }

      // No ?next= means their own dashboard.
      navigate(next ?? dash(result.user))
    } catch (err) {
      setError(err.response?.data?.message || 'Login failed. Check your credentials.')
    } finally {
      setBusy(false)
    }
  }

  function social(provider) {
    // Sign-in only: no intent=signup, so an email with no account is bounced
    // to /register rather than created here.
    return startSocialSignIn(provider).catch((err) =>
      setError(err?.response?.data?.message || 'Could not start sign-in. Reload the page and try again.')
    )
  }

  // The password was right, but the account is protected. Swap the whole form
  // rather than stacking a second one under it.
  if (challenge) {
    return (
      <AuthLayout
        title="Two-factor authentication"
        subtitle="Enter the code from your authenticator app"
      >
        <TwoFactorChallengeForm
          challenge={challenge}
          onSignedIn={(data) => {
            const signedIn = adoptSession(data)
            navigate(next ?? dash(signedIn))
          }}
          onCancel={() => {
            setChallenge(null)
            setPassword('')
          }}
        />
      </AuthLayout>
    )
  }

  return (
    <AuthLayout title="Welcome back">
      {searchParams.get('reset') === '1' && !error && (
        <div className="mb-4 rounded-xl bg-success-soft px-3 py-2 text-sm text-success">
          Your password has been reset. Sign in with the new one.
          {location.state?.disconnectedAiApps?.length > 0 && (
            <span className="mt-1 block">
              Your AI assistant connections ({location.state.disconnectedAiApps.join(', ')}) were disconnected. Connect
              them again after you sign in.
            </span>
          )}
        </div>
      )}
      {error && (
        <div className="mb-4 rounded-xl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}

      <SocialSignIn google={googleEnabled} github={githubEnabled} onSelect={social} />

      <form onSubmit={submit} className="space-y-5">
        <Field label="Email">
          <Input
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder="you@company.com"
            autoComplete="email"
            required
            autoFocus
          />
        </Field>
        <Field label="Password">
          <PasswordInput
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="current-password"
            required
          />
        </Field>
        <div className="flex items-center justify-between gap-3">
          <Checkbox
            label="Remember me"
            checked={remember}
            onChange={(e) => setRemember(e.target.checked)}
            className="items-center text-[15px] text-text"
          />
          <Link
            to="/forgot-password"
            className="shrink-0 text-[15px] text-muted underline underline-offset-4 hover:text-accent"
          >
            Forgot password?
          </Link>
        </div>
        <Button type="submit" className="w-full" disabled={busy}>
          {busy ? 'Signing in…' : 'Sign in'}
        </Button>
      </form>

      <p className="mt-6 text-center text-[15px] text-muted">
        Don&rsquo;t have an account yet?
        <Link to="/register" className="ml-2 font-medium text-accent hover:underline">
          Sign up
        </Link>
      </p>
    </AuthLayout>
  )
}

// Login / register / password-reset chrome: a plain dark backdrop (.auth-space
// in index.css) with the card centred on it. Dark-only like the marketing
// pages - data-theme="dark" + .landing-theme scope the indigo dark tokens to
// this subtree, which is why there is no theme toggle here.
export function AuthLayout({ title, subtitle, wide = false, children }) {
  return (
    <div
      data-theme="dark"
      className="landing-theme auth-space relative isolate flex min-h-dvh items-center justify-center overflow-hidden bg-bg px-4 py-10"
    >
      {/* Landing hero indigo, softened for a full page (.auth-glow). */}
      <div aria-hidden="true" className="auth-glow pointer-events-none absolute inset-0 -z-10" />
      {/* wide: the register form, which is too tall for a laptop screen at the
          narrow width - the extra room lets Name and Email share a row. */}
      <div
        className={`${wide ? 'max-w-[36rem]' : 'max-w-[27rem]'} relative w-full rounded-3xl border border-border-glass bg-surface/90 px-8 py-10 shadow-[0_30px_80px_-20px_rgba(0,0,0,0.6)] sm:px-10`}
      >
        <div className="mb-7 flex flex-col items-center text-center">
          <Link
            to="/"
            aria-label="Sendscape home"
            className="mb-6 transition-opacity hover:opacity-85"
          >
            <Logo className="h-9 w-auto text-text sm:h-10" />
          </Link>
          <h1 className="text-2xl font-semibold tracking-tight text-text">{title}</h1>
          {subtitle && <p className="mt-1.5 text-[15px] text-muted">{subtitle}</p>}
        </div>
        {children}
      </div>
    </div>
  )
}

export function Divider() {
  return (
    <div className="my-6 flex items-center gap-3">
      <div className="h-px flex-1 bg-border" />
      <span className="text-sm text-muted">OR</span>
      <div className="h-px flex-1 bg-border" />
    </div>
  )
}

/**
 * The social sign-in buttons plus the OR divider, or nothing when no provider
 * is enabled. One provider gets a full-width "Continue with X"; two sit side by
 * side with just the provider name, so the card does not grow taller.
 */
export function SocialSignIn({ google, github, onSelect }) {
  const providers = [
    google && { key: 'google', name: 'Google', icon: <GoogleIcon /> },
    github && { key: 'github', name: 'GitHub', icon: <GithubIcon /> },
  ].filter(Boolean)

  if (providers.length === 0) return null

  const single = providers.length === 1

  return (
    <>
      <div className={single ? '' : 'grid grid-cols-2 gap-3'}>
        {providers.map((p) => (
          <SocialButton key={p.key} icon={p.icon} onClick={() => onSelect(p.key)}>
            {single ? `Continue with ${p.name}` : p.name}
          </SocialButton>
        ))}
      </div>
      <Divider />
    </>
  )
}

// Hover turns the border indigo and tints the fill.
function SocialButton({ icon, onClick, children }) {
  return (
    <button
      type="button"
      onClick={onClick}
      className="inline-flex h-12 w-full items-center justify-center gap-2.5 rounded-[0.875rem] border border-accent/35 bg-white/10 px-4 text-[15px] font-medium text-text transition-colors duration-200 hover:border-accent hover:bg-accent-fill/25 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/50 active:bg-accent-fill/35"
    >
      {icon}
      {children}
    </button>
  )
}

// GitHub's mark (simple-icons, CC0). currentColor, so it is white on the dark
// auth card and follows the text colour anywhere else.
export function GithubIcon({ className = 'h-4 w-4' }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
      <path d="M12 .297c-6.63 0-12 5.373-12 12 0 5.303 3.438 9.8 8.205 11.385.6.113.82-.258.82-.577 0-.285-.01-1.04-.015-2.04-3.338.724-4.042-1.61-4.042-1.61C4.422 18.07 3.633 17.7 3.633 17.7c-1.087-.744.084-.729.084-.729 1.205.084 1.838 1.236 1.838 1.236 1.07 1.835 2.809 1.305 3.495.998.108-.776.417-1.305.76-1.605-2.665-.3-5.466-1.332-5.466-5.93 0-1.31.465-2.38 1.235-3.22-.135-.303-.54-1.523.105-3.176 0 0 1.005-.322 3.3 1.23.96-.267 1.98-.399 3-.405 1.02.006 2.04.138 3 .405 2.28-1.552 3.285-1.23 3.285-1.23.645 1.653.24 2.873.12 3.176.765.84 1.23 1.91 1.23 3.22 0 4.61-2.805 5.625-5.475 5.92.42.36.81 1.096.81 2.22 0 1.606-.015 2.896-.015 3.286 0 .315.21.69.825.57C20.565 22.092 24 17.592 24 12.297c0-6.627-5.373-12-12-12" />
    </svg>
  )
}

export function GoogleIcon() {
  return (
    <svg className="h-4 w-4" viewBox="0 0 24 24">
      <path
        fill="#4285F4"
        d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.77h3.57c2.08-1.92 3.27-4.74 3.27-8.1z"
      />
      <path
        fill="#34A853"
        d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23z"
      />
      <path
        fill="#FBBC05"
        d="M5.84 14.1a6.6 6.6 0 0 1 0-4.2V7.06H2.18a11 11 0 0 0 0 9.88l3.66-2.84z"
      />
      <path
        fill="#EA4335"
        d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1A11 11 0 0 0 2.18 7.06l3.66 2.84C6.71 7.3 9.14 5.38 12 5.38z"
      />
    </svg>
  )
}
