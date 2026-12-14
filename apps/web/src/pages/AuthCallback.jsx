import { useEffect, useRef, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { dash } from '../lib/paths'
import api from '../lib/api'
import { safeNext } from '../lib/safeRedirect'
import { useAuth } from '../auth/AuthContext'
import { Spinner } from '../components/ui'
import TwoFactorChallengeForm from '../components/TwoFactorChallengeForm'
import { AuthLayout, takeSocialNonce } from './Login'
import { edition } from '../edition'

// Lands here after a social sign-in (Google, GitHub).
//
// Google cannot carry Login's ?next=, so a page that needs the person back
// after sign-in (OAuthContinue - connecting an AI assistant) leaves the path
// in sessionStorage. Same-origin paths only (safeNext), read once.
function takePostLoginNext() {
  try {
    const next = sessionStorage.getItem('postLoginNext')
    sessionStorage.removeItem('postLoginNext')
    return safeNext(next)
  } catch {
    return null
  }
}
//
// The backend leaves only ?code= - a one-time code good for 60 seconds, never
// a token. It is redeemed by POST together with the nonce this tab stored when
// it started the flow (startSocialSignIn), so a callback link from someone
// else's sign-in cannot log this browser into their account (login CSRF).
// The exchange answers with a token, or with a 2FA challenge when the account
// has two-factor on (the callback would otherwise be a way past it).
export default function AuthCallback() {
  const [params] = useSearchParams()
  const { adoptToken, adoptSession } = useAuth()
  const navigate = useNavigate()
  const [error, setError] = useState('')
  const [challenge, setChallenge] = useState(null)
  const ran = useRef(false)

  useEffect(() => {
    if (ran.current) return
    ran.current = true

    const code = params.get('code')
    const nonce = takeSocialNonce()
    // Keep the code out of history and out of any Referer from here on.
    window.history.replaceState(window.history.state, '', window.location.pathname)

    if (!code || !nonce) {
      setError('This sign-in link is not valid in this browser. Please sign in again.')
      return
    }

    api
      .post('/auth/social/exchange', { code, nonce })
      .then(({ data }) => {
        if (data.two_factor) {
          setChallenge(data.challenge)
          return null
        }
        return adoptToken(data.token).then((u) => {
          // new: this sign-in CREATED the account (SocialAuthController).
          if (data.new) {
            edition.afterSignup('social')
          }
          navigate(takePostLoginNext() ?? dash(u), { replace: true })
        })
      })
      .catch(() => setError('Could not complete sign-in. Please sign in again.'))
  }, [params, adoptToken, navigate])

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
            navigate(takePostLoginNext() ?? dash(signedIn), { replace: true })
          }}
        />
      </AuthLayout>
    )
  }

  return (
    <div data-theme="dark" className="landing-theme auth-space flex min-h-dvh items-center justify-center bg-bg">
      {error ? (
        <div className="text-center">
          <p className="text-sm text-danger">{error}</p>
          <a href="/login" className="mt-2 inline-block text-sm text-accent hover:underline">
            Back to sign in
          </a>
        </div>
      ) : (
        <div className="flex flex-col items-center gap-3 text-muted">
          <Spinner />
          <p className="text-sm">Signing you in…</p>
        </div>
      )}
    </div>
  )
}
