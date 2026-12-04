import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { CheckCircle2, MailX } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, Spinner } from '../components/ui'
import ThemeToggle from '../components/ThemeToggle'
import Logo from '../components/Logo'
import { PublicFooter } from '../components/PublicPageLayout'

// Public opt-out from SENDSCAPE'S OWN product email - the human-facing half of
// the List-Unsubscribe flow on our announcements.
//
// Deliberately a different page, route and token from /unsubscribe/:token,
// which is a CUSTOMER's audience surface. Someone landing here is a Sendscape
// user, not one of their contacts, and the copy has to make clear that only
// product news stops: alerts, security notices and billing mail continue.
export default function EmailPreferences() {
  const { token } = useParams()
  const [info, setInfo] = useState(null)
  const [state, setState] = useState('loading') // loading | ready | done | invalid
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    document.title = 'Sendscape - Email preferences'
    api
      .get(`/email-preferences/${token}`)
      .then((r) => {
        setInfo(r.data.data)
        setState(r.data.data.subscribed ? 'ready' : 'done')
      })
      .catch(() => setState('invalid'))
    return () => {
      document.title = 'Sendscape'
    }
  }, [token])

  async function unsubscribe() {
    setBusy(true)
    try {
      await api.post(`/email-preferences/${token}`)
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

          {state === 'invalid' && (
            <>
              <MailX className="mx-auto h-8 w-8 text-muted" />
              <h1 className="mt-4 text-lg font-semibold text-text">Link not found</h1>
              <p className="mt-2 text-sm text-muted">
                This link is invalid or no longer exists.
              </p>
            </>
          )}

          {state === 'ready' && (
            <>
              <MailX className="mx-auto h-8 w-8 text-muted" />
              <h1 className="mt-4 text-lg font-semibold text-text">Stop product updates?</h1>
              <p className="mt-2 text-sm text-muted">
                Stop sending product news and deliverability tips to{' '}
                <span className="font-mono text-text">{info.email}</span>?
              </p>
              <Button onClick={unsubscribe} disabled={busy} className="mt-6 w-full">
                {busy ? 'Unsubscribing…' : 'Unsubscribe'}
              </Button>
              <p className="mt-3 text-xs text-muted">
                Alerts about your account, security notices and billing emails keep coming - those
                are not marketing.
              </p>
            </>
          )}

          {state === 'done' && (
            <>
              <CheckCircle2 className="mx-auto h-8 w-8 text-success" />
              <h1 className="mt-4 text-lg font-semibold text-text">
                You&apos;re unsubscribed
              </h1>
              <p className="mt-2 text-sm text-muted">
                {info ? (
                  <>
                    <span className="font-mono text-text">{info.email}</span> won&apos;t receive
                    product updates from Sendscape anymore.
                  </>
                ) : (
                  "You won't receive product updates from Sendscape anymore."
                )}
              </p>
              <p className="mt-3 text-xs text-muted">
                You can turn them back on any time in Settings.
              </p>
            </>
          )}
        </Card>
      </main>

      <PublicFooter />
    </div>
  )
}
