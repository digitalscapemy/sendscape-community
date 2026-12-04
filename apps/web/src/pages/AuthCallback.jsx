import { useEffect, useRef, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { dash } from '../lib/paths'
import { useAuth } from '../auth/AuthContext'
import { Spinner } from '../components/ui'
import TwoFactorChallengeForm from '../components/TwoFactorChallengeForm'
import { AuthLayout } from './Login'
import { edition } from '../edition'

// Lands here after a social sign-in (Google, GitHub).
//
// Google cannot carry Login's ?next=, so a page that needs the person back
// after sign-in (OAuthContinue - connecting an AI assistant) leaves the path
// in sessionStorage. Same-site paths only, read once.
function takePostLoginNext() {
  try {
    const next = sessionStorage.getItem('postLoginNext')
    sessionStorage.removeItem('postLoginNext')
    return next && next.startsWith('/') && !next.startsWith('//') ? next : null
  } catch {
    return null
  }
}
//
// Two possible params: ?token= for an ordinary sign-in, or ?challenge= when the
// account has two-factor on. The second exists because the OAuth callback would
// otherwise be a way straight past 2FA.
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

    const pendingChallenge = params.get('challenge')
    if (pendingChallenge) {
      setChallenge(pendingChallenge)
      return
    }

    const token = params.get('token')
    if (!token) {
      setError('Missing sign-in token.')
      return
    }

    adoptToken(token)
      .then((u) => {
        // new=1: this sign-in CREATED the account (SocialAuthController).
        if (params.get('new') === '1') {
          edition.afterSignup('social')
        }
        navigate(takePostLoginNext() ?? dash(u), { replace: true })
      })
      .catch(() => setError('Could not complete sign-in.'))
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
    <div className="grid-paper flex h-full items-center justify-center bg-bg">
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
