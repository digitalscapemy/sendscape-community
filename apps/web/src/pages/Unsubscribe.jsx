import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { CheckCircle2, FlaskConical, MailX } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, Spinner } from '../components/ui'
import ThemeToggle from '../components/ThemeToggle'
import Logo from '../components/Logo'
import { PublicFooter } from '../components/PublicPageLayout'

// Public unsubscribe page - the human-facing half of the List-Unsubscribe
// flow. Renders outside AppShell; no auth.
export default function Unsubscribe() {
  const { token } = useParams()
  const [info, setInfo] = useState(null)
  const [state, setState] = useState('loading') // loading | ready | done | invalid
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    document.title = 'Sendscape - Unsubscribe'
    // A test send links here with the literal token "test" (no contact can
    // own it) - explain, and never hit the API.
    if (token === 'test') {
      setState('test')
      return
    }
    api
      .get(`/unsubscribe/${token}`)
      .then((r) => {
        setInfo(r.data.data)
        setState(r.data.data.unsubscribed ? 'done' : 'ready')
      })
      .catch(() => setState('invalid'))
    return () => {
      document.title = 'Sendscape'
    }
  }, [token])

  async function unsubscribe() {
    setBusy(true)
    try {
      await api.post(`/unsubscribe/${token}`)
      setState('done')
    } finally {
      setBusy(false)
    }
  }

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
          {state === 'loading' && (
            <div className="flex justify-center py-6">
              <Spinner />
            </div>
          )}

          {state === 'test' && (
            <>
              <FlaskConical className="mx-auto h-8 w-8 text-muted" />
              <h1 className="mt-4 text-lg font-semibold text-text">This was a test send</h1>
              <p className="mt-2 text-sm text-muted">
                Nothing was changed. In the real broadcast every recipient gets their own unsubscribe link here.
              </p>
            </>
          )}

          {state === 'invalid' && (
            <>
              <MailX className="mx-auto h-8 w-8 text-muted" />
              <h1 className="mt-4 text-lg font-semibold text-text">Link not found</h1>
              <p className="mt-2 text-sm text-muted">
                This unsubscribe link is invalid or no longer exists.
              </p>
            </>
          )}

          {state === 'ready' && (
            <>
              <MailX className="mx-auto h-8 w-8 text-muted" />
              <h1 className="mt-4 text-lg font-semibold text-text">Unsubscribe</h1>
              <p className="mt-2 text-sm text-muted">
                Stop receiving marketing emails sent to{' '}
                <span className="font-mono text-text">{info.email}</span>?
              </p>
              <Button onClick={unsubscribe} disabled={busy} className="mt-6 w-full">
                {busy ? 'Unsubscribing…' : 'Unsubscribe'}
              </Button>
              <p className="mt-3 text-xs text-muted">
                You&apos;ll still receive transactional emails like receipts and password resets.
              </p>
            </>
          )}

          {state === 'done' && (
            <>
              <CheckCircle2 className="mx-auto h-8 w-8 text-success" />
              <h1 className="mt-4 text-lg font-semibold text-text">You&apos;re unsubscribed</h1>
              <p className="mt-2 text-sm text-muted">
                {info ? (
                  <>
                    <span className="font-mono text-text">{info.email}</span> won&apos;t receive marketing
                    emails from this sender anymore.
                  </>
                ) : (
                  'You won’t receive marketing emails from this sender anymore.'
                )}
              </p>
            </>
          )}
        </Card>
      </main>

      <PublicFooter />
    </div>
  )
}
