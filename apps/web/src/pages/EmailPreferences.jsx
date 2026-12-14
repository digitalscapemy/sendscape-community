import { useEffect, useState } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { CheckCircle2, MailX } from 'lucide-react'
import api from '../lib/api'
import { Button, Spinner } from '../components/ui'
import PublicCardLayout, { publicCard } from '../components/PublicPageLayout'

// Public opt-out from SENDSCAPE'S OWN product email - the human-facing half of
// the List-Unsubscribe flow on our announcements.
//
// Deliberately a different page, route and token from /unsubscribe/:token,
// which is a CUSTOMER's audience surface. Someone landing here is a Sendscape
// user, not one of their contacts, and the copy has to make clear that only
// product news stops: alerts, security notices and billing mail continue.
//
// ?topic=policy-updates (the link in the policy-update email) stops THOSE
// emails instead; the dashboard notice then tells the account about changes.
export default function EmailPreferences() {
  const { token } = useParams()
  const [params] = useSearchParams()
  const policy = params.get('topic') === 'policy-updates'
  const [info, setInfo] = useState(null)
  const [state, setState] = useState('loading') // loading | ready | done | invalid
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    document.title = 'Sendscape - Email preferences'
    api
      .get(`/email-preferences/${token}`)
      .then((r) => {
        setInfo(r.data.data)
        setState((policy ? r.data.data.policy_updates : r.data.data.subscribed) ? 'ready' : 'done')
      })
      .catch(() => setState('invalid'))
    return () => {
      document.title = 'Sendscape'
    }
  }, [token, policy])

  async function unsubscribe() {
    setBusy(true)
    try {
      await api.post(policy ? `/email-preferences/${token}/policy-updates` : `/email-preferences/${token}`)
      setState('done')
    } finally {
      setBusy(false)
    }
  }

  return (
    <PublicCardLayout>
      <div className={publicCard}>
        {state === 'loading' && (
          <div className="flex justify-center py-6">
            <Spinner />
          </div>
        )}

        {state === 'invalid' && (
          <>
            <MailX className="mx-auto h-8 w-8 text-muted" />
            <h1 className="mt-4 text-lg font-semibold text-text">Link not found</h1>
            <p className="mt-2 text-sm text-muted">This link is invalid or no longer exists.</p>
          </>
        )}

        {state === 'ready' && (
          <>
            <MailX className="mx-auto h-8 w-8 text-muted" />
            <h1 className="mt-4 text-lg font-semibold text-text">
              {policy ? 'Stop policy update emails?' : 'Stop product updates?'}
            </h1>
            <p className="mt-2 text-sm text-muted">
              {policy ? 'Stop emailing changes to our Terms and policies to' : 'Stop sending product news and deliverability tips to'}{' '}
              <span className="font-mono text-text">{info.email}</span>?
            </p>
            <Button onClick={unsubscribe} disabled={busy} className="mt-6 w-full">
              {busy ? 'Unsubscribing…' : 'Unsubscribe'}
            </Button>
            <p className="mt-3 text-xs text-muted">
              {policy
                ? 'We will show policy changes in your dashboard instead, and ask you to confirm you have read them.'
                : 'Alerts about your account, security notices and billing emails keep coming - those are not marketing.'}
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
                  <span className="font-mono text-text">{info.email}</span> won&apos;t receive{' '}
                  {policy ? 'policy update emails' : 'product updates'} from Sendscape anymore.
                </>
              ) : (
                `You won't receive ${policy ? 'policy update emails' : 'product updates'} from Sendscape anymore.`
              )}
            </p>
            <p className="mt-3 text-xs text-muted">
              {policy
                ? 'Policy changes will appear in your dashboard instead. You can turn the emails back on any time in Settings.'
                : 'You can turn them back on any time in Settings.'}
            </p>
          </>
        )}
      </div>
    </PublicCardLayout>
  )
}
