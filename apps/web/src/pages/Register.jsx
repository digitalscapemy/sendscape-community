import { useState } from 'react'
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import { Button, Checkbox, Field, Input, PasswordInput } from '../components/ui'
import Turnstile from '../components/Turnstile'
import { dash } from '../lib/paths'
import { edition } from '../edition'
import { AuthLayout, SocialSignIn, startSocialSignIn, useAuthConfig } from './Login'

export default function Register() {
  const { user, register } = useAuth()
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const { google: googleEnabled, github: githubEnabled, turnstileSiteKey, signups } = useAuthConfig()
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  // Unticked by default and never pre-checked: PDPA 2024 expects consent to be
  // an affirmative act, and the backend records when and from where it was given.
  const [newsletter, setNewsletter] = useState(false)
  // The Terms + Acceptable Use Policy: a required, explicit tick. The backend
  // refuses the signup without it and records version, time and IP.
  const [acceptTerms, setAcceptTerms] = useState(false)
  // The login page's Google/GitHub button only signs in existing accounts;
  // a first-timer is bounced here to create one deliberately.
  const [error, setError] = useState(
    searchParams.get('error') === 'no-account'
      ? 'No Sendscape account uses that email yet. Create one below with the Google or GitHub button on this page.'
      : '',
  )
  const [busy, setBusy] = useState(false)
  // Single-use, so a rejected submit has to spend a fresh one - bumping
  // turnstileNonce resets the widget.
  const [turnstileToken, setTurnstileToken] = useState('')
  const [turnstileNonce, setTurnstileNonce] = useState(0)
  if (user) return <Navigate to={dash(user)} replace />

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const created = await register({
        name,
        email,
        password,
        newsletter,
        acceptTerms,
        turnstileToken,
      })
      // Fired only once the account EXISTS (201), never on the button press.
      edition.afterSignup('email')
      navigate(dash(created))
    } catch (err) {
      const errs = err.response?.data?.errors
      setError(
        err.response?.status === 429
          ? 'Too many sign-ups from this network. Please try again later.'
          : errs
            ? Object.values(errs)[0][0]
            : 'Registration failed.'
      )
      // The token Cloudflare issued has now been spent, whatever the reason we
      // came back - without a reset the retry fails on the token, not the fix.
      setTurnstileNonce((n) => n + 1)
    } finally {
      setBusy(false)
    }
  }

  function social(provider) {
    // The provider never sees the register form, so the referral rides along
    // in the OAuth state parameter instead - the backend packs and verifies
    // it. A promo code travels the same way.
    // intent=signup is what allows the callback to CREATE an account; the
    // same button on the login page only signs existing accounts in.
    return startSocialSignIn(provider, { intent: 'signup' })
  }

  return (
    <AuthLayout
      wide
      title="Create your account"
      subtitle={edition.signupSubtitle}
    >
      {error && (
        <div className="mb-4 rounded-xl bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}

      <edition.SignupNotice />
      {!signups && (
        <div className="mb-4 rounded-xl bg-warning-soft px-3 py-2 text-sm text-warning">
          Signups are closed on this instance. If you were invited to a team, use the email address the invitation
          was sent to.
        </div>
      )}
      <SocialSignIn google={googleEnabled} github={githubEnabled} onSelect={social} />

      <form onSubmit={submit} className="space-y-5">
        <div className="grid gap-5 sm:grid-cols-2 sm:gap-4">
          <Field label="Name">
            <Input
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="Your full name"
              autoComplete="name"
              required
              autoFocus
            />
          </Field>
          <Field label="Email">
            <Input
              type="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="you@company.com"
              autoComplete="email"
              required
            />
          </Field>
        </div>
        <Field label="Password" hint="At least 8 characters">
          <PasswordInput
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="new-password"
            required
          />
        </Field>
        <Checkbox
          checked={acceptTerms}
          onChange={(e) => setAcceptTerms(e.target.checked)}
          required
          label={
            <>
              I agree to the{' '}
              <Link to="/terms" target="_blank" className="text-accent hover:underline">
                Terms of Service
              </Link>{' '}
              and the{' '}
              <Link to="/policies/acceptable-use" target="_blank" className="text-accent hover:underline">
                Acceptable Use Policy
              </Link>
              . I will only email people who asked to hear from me.
            </>
          }
        />
        <Checkbox
          checked={newsletter}
          onChange={(e) => setNewsletter(e.target.checked)}
          label="Send me product updates and deliverability tips from Sendscape. Optional, and you can unsubscribe any time."
        />
        <Turnstile
          siteKey={turnstileSiteKey}
          onToken={setTurnstileToken}
          resetSignal={turnstileNonce}
          onError={() => setError('The anti-spam check could not load. Please refresh and try again.')}
        />
        <Button
          type="submit"
          className="w-full"
          disabled={busy || !acceptTerms || (Boolean(turnstileSiteKey) && !turnstileToken)}
        >
          {busy ? 'Creating…' : 'Create account'}
        </Button>
      </form>

      <p className="mt-3 text-center text-xs text-muted">
        By continuing with Google or GitHub, you agree to the{' '}
        <Link to="/terms" className="text-accent hover:underline">
          Terms of Service
        </Link>{' '}
        and{' '}
        <Link to="/policies/acceptable-use" className="text-accent hover:underline">
          Acceptable Use Policy
        </Link>
        . See our{' '}
        <Link to="/privacy" className="text-accent hover:underline">
          Privacy Policy
        </Link>
        .
      </p>

      <p className="mt-6 text-center text-[15px] text-muted">
        Already have an account?
        <Link to="/login" className="ml-2 font-medium text-accent hover:underline">
          Sign in
        </Link>
      </p>
    </AuthLayout>
  )
}
