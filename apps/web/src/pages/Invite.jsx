import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { AlertCircle, UsersRound } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { Button, Card, Spinner } from '../components/ui'
import ThemeToggle from '../components/ThemeToggle'
import Logo from '../components/Logo'
import { PublicFooter } from '../components/PublicPageLayout'

// Public accept page for a team invitation.
//
// Three audiences land here and all three have to be handled, because the link
// arrives by email and whoever clicks it may be in any of these states:
//   - signed in as the invited address        -> one button
//   - signed in as somebody else              -> say so, offer to sign out
//   - not signed in, with or without an account
export default function Invite() {
  const { token } = useParams()
  const { user, loading, switchAccount, logout } = useAuth()
  const navigate = useNavigate()
  const [info, setInfo] = useState(null)
  const [state, setState] = useState('loading') // loading | ready | invalid
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    document.title = 'Sendscape - Invitation'
    api
      .get(`/invitations/${token}`)
      .then((r) => {
        setInfo(r.data.data)
        setState('ready')
      })
      .catch(() => setState('invalid'))
    return () => {
      document.title = 'Sendscape'
    }
  }, [token])

  async function accept() {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post(`/invitations/token/${token}/accept`)
      await switchAccount(data.data.account.id)
      navigate(dash(data.data.account), { replace: true })
    } catch (err) {
      setError(err.response?.data?.message || 'Could not accept this invitation.')
    } finally {
      setBusy(false)
    }
  }

  const next = encodeURIComponent(`/invite/${token}`)
  const matches = user && info && user.email?.toLowerCase() === info.email?.toLowerCase()

  return (
    <div className="grid-paper flex min-h-full flex-col bg-bg">
      <header className="mx-auto flex w-full max-w-5xl items-center justify-between px-6 py-5">
        <Link to="/" className="flex items-center gap-2">
          <Logo className="h-[22px] w-auto text-text" />
        </Link>
        <ThemeToggle />
      </header>

      <main className="mx-auto flex w-full max-w-md flex-1 items-center px-6 py-10">
        <Card className="w-full px-6 py-8 text-center">
          {(state === 'loading' || loading) && (
            <div className="flex justify-center py-6">
              <Spinner />
            </div>
          )}

          {state === 'invalid' && (
            <>
              <AlertCircle className="mx-auto h-8 w-8 text-muted" />
              <h1 className="mt-4 text-lg font-semibold text-text">Invitation not found</h1>
              <p className="mt-2 text-sm text-muted">
                This link is invalid, was revoked, or has already been used.
              </p>
            </>
          )}

          {state === 'ready' && !loading && (
            <>
              <UsersRound className="mx-auto h-8 w-8 text-muted" />
              <h1 className="mt-4 text-lg font-semibold text-text">
                Join {info.account?.name ?? 'this account'}
              </h1>
              <p className="mt-2 text-sm text-muted">
                You have been invited as a <span className="text-text">{info.role}</span>, at{' '}
                <span className="font-mono text-text">{info.email}</span>.
              </p>

              {error && (
                <div className="mt-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
                  {error}
                </div>
              )}

              {info.expired ? (
                <p className="mt-6 text-sm text-danger">
                  This invitation has expired. Ask for a new one.
                </p>
              ) : !user ? (
                <div className="mt-6 space-y-2">
                  <Button className="w-full" onClick={() => navigate(`/login?next=${next}`)}>
                    Sign in to accept
                  </Button>
                  <Button
                    variant="outline"
                    className="w-full"
                    onClick={() => navigate(`/register?next=${next}`)}
                  >
                    Create an account
                  </Button>
                  <p className="pt-1 text-xs text-muted">
                    Use {info.email} - the invitation only works for that address.
                  </p>
                </div>
              ) : matches ? (
                <Button className="mt-6 w-full" onClick={accept} disabled={busy}>
                  {busy ? 'Joining…' : `Join ${info.account?.name ?? 'the account'}`}
                </Button>
              ) : (
                <div className="mt-6 space-y-2">
                  <p className="text-sm text-muted">
                    You are signed in as <span className="font-mono text-text">{user.email}</span>,
                    but this invitation is for{' '}
                    <span className="font-mono text-text">{info.email}</span>.
                  </p>
                  <Button
                    variant="outline"
                    className="w-full"
                    onClick={async () => {
                      await logout()
                      navigate(`/login?next=${next}`)
                    }}
                  >
                    Sign out and use {info.email}
                  </Button>
                </div>
              )}

              {user && matches && (
                <p className="mt-3 text-xs text-muted">
                  Joining does not merge accounts.{' '}
                  <Link to={dash(user)} className="text-accent hover:underline">
                    Your own account
                  </Link>{' '}
                  keeps working exactly as before.
                </p>
              )}
            </>
          )}
        </Card>
      </main>

      <PublicFooter />
    </div>
  )
}
