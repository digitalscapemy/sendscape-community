import { useEffect, useRef, useState } from 'react'
import { Link, Navigate, useSearchParams } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { Spinner } from '../components/ui'
import { AuthLayout } from './Login'

// Step 2 of connecting an AI assistant (claude.ai, ChatGPT, Cursor) over
// OAuth. The API host's /oauth/authorize needs a session of its own, but
// signing in happens here - password, Google, 2FA and all. So the API host
// sends a signed-out person to this page; once they are signed in we ask
// for a one-time link that signs the API host in as them, and follow it back
// to the consent screen. See McpOAuthController on the backend.
//
// ?n= is a nonce the API host stored in THIS browser's session; the handoff
// link only works with it, so a link minted in someone else's browser cannot
// sign this one in. It has to survive the sign-in detour, hence `here`.
export default function OAuthContinue() {
  const { user, loading } = useAuth()
  const [params] = useSearchParams()
  const nonce = params.get('n') ?? ''
  const here = `/oauth/continue?n=${encodeURIComponent(nonce)}`
  const [error, setError] = useState(
    /^[A-Za-z0-9]{40}$/.test(nonce) ? '' : 'This link is incomplete. Start the connection again from your AI assistant.',
  )
  const ran = useRef(false)

  useEffect(() => {
    if (!user || ran.current || error) return
    ran.current = true
    try {
      sessionStorage.removeItem('postLoginNext') // arrived; never redirect a later sign-in here
    } catch {
      // ignore
    }
    api
      .post('/mcp/handoff', { nonce })
      .then(({ data }) => window.location.assign(data.url))
      .catch((e) =>
        setError(
          e?.response?.data?.message ??
            'Could not continue the connection. Go back to your AI assistant and try again.',
        ),
      )
  }, [user, nonce, error])

  if (loading) return null
  // Google sign-in returns through /auth/callback, which honours this too.
  if (!user) {
    try {
      sessionStorage.setItem('postLoginNext', here)
    } catch {
      // Storage blocked: password sign-in still carries ?next=.
    }
    return <Navigate to={`/login?next=${encodeURIComponent(here)}`} replace />
  }

  return (
    <AuthLayout title="Connect an AI assistant" subtitle={`Signed in as ${user.email}`}>
      {error ? (
        <div className="space-y-4 text-sm">
          <p className="text-danger">{error}</p>
          <Link to="/" className="text-accent hover:underline">
            Back to Sendscape
          </Link>
        </div>
      ) : (
        <div className="flex items-center justify-center gap-3 py-2 text-sm text-muted">
          <Spinner /> Taking you to the permission screen...
        </div>
      )}
    </AuthLayout>
  )
}
