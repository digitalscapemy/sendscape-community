import { useEffect, useState } from 'react'
import { AlertCircle, CheckCircle2, FlaskConical, XCircle } from 'lucide-react'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { Button, Input, Modal, Spinner } from './ui'

// Preview + test send, shared by the compose screen (drafts) and the
// read-only scheduled view. Both take a SAVED broadcast id: the compose page
// saves before opening them so what you see is what the server will render.

export function PreviewModal({ broadcastId, open, onClose }) {
  const [data, setData] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!open || !broadcastId) return
    setData(null)
    setError('')
    api
      .get(`/broadcasts/${broadcastId}/preview`)
      .then((r) => setData(r.data.data))
      .catch((err) => setError(err.response?.data?.message || 'Could not render the preview.'))
  }, [open, broadcastId])

  return (
    <Modal open={open} onClose={onClose} title="Preview" size="xl">
      {error && (
        <p className="flex items-center gap-1.5 text-sm text-danger">
          <AlertCircle className="h-4 w-4 shrink-0" /> {error}
        </p>
      )}
      {!data && !error && (
        <div className="flex justify-center py-12">
          <Spinner />
        </div>
      )}
      {data && (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted">
            <span>
              {data.sample ? (
                <>
                  Previewing as <span className="font-mono text-text">{data.sample.email}</span>
                </>
              ) : (
                'No contacts in this audience yet - showing fallbacks only.'
              )}
            </span>
            {data.unknown_tags.length > 0 && (
              <span className="flex items-center gap-1 rounded-md bg-warning-soft px-2 py-1 text-warning">
                <AlertCircle className="h-3.5 w-3.5" />
                Unknown tag{data.unknown_tags.length === 1 ? '' : 's'}:{' '}
                {data.unknown_tags.map((t) => `{{${t}}}`).join(', ')} - these render as nothing
              </span>
            )}
          </div>
          <div className="rounded-lg border border-border bg-surface-2 px-3 py-2 text-sm">
            <span className="text-muted">Subject: </span>
            <span className="text-text">{data.subject || '(no subject)'}</span>
          </div>
          {/* sandbox="" = no scripts, no forms, no navigation from the customer's HTML. */}
          <iframe
            title="Broadcast preview"
            sandbox=""
            srcDoc={data.html}
            className="h-[60vh] w-full rounded-lg border border-border bg-white"
          />
        </div>
      )}
    </Modal>
  )
}

export function TestSendModal({ broadcastId, open, onClose }) {
  const { user } = useAuth()
  const [to, setTo] = useState([''])
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (open) {
      setTo([user?.email || ''])
      setResult(null)
      setError('')
    }
  }, [open, user?.email])

  async function send() {
    setBusy(true)
    setError('')
    setResult(null)
    const addresses = to.map((a) => a.trim()).filter(Boolean)
    try {
      const { data } = await api.post(`/broadcasts/${broadcastId}/test`, { to: addresses })
      setResult(data.data)
    } catch (err) {
      if (err.response?.data?.error === 'quota_exceeded') {
        // Test sends draw on the transactional quota, one per recipient.
        setError(err.response.data.message)
      } else if (err.response?.status === 429) {
        setError('Slow down - up to six test sends a minute and 30 an hour. Try again shortly.')
      } else {
        const errors = err.response?.data?.errors
        setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not send the test.')
      }
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={onClose} title="Send a test">
      <div className="space-y-4 text-sm">
        <p className="text-muted">
          A real email through your domain, with <span className="font-mono text-text">[TEST]</span> in the subject
          and the unsubscribe link disarmed. Merge tags render with your first contact&apos;s details.
        </p>
        {error && (
          <p className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}
        {result ? (
          <ul className="space-y-1.5">
            {result.sent.map((a) => (
              <li key={a} className="flex items-center gap-2 text-success">
                <CheckCircle2 className="h-4 w-4 shrink-0" /> <span className="font-mono text-xs">{a}</span>
              </li>
            ))}
            {result.failed.map((f) => (
              <li key={f.to} className="flex items-start gap-2 text-danger">
                <XCircle className="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                  <span className="font-mono text-xs">{f.to}</span>
                  <span className="block text-xs text-muted">{f.message}</span>
                </span>
              </li>
            ))}
          </ul>
        ) : (
          <div className="space-y-2">
            {to.map((address, i) => (
              <Input
                key={i}
                type="email"
                value={address}
                onChange={(e) => setTo((list) => list.map((a, j) => (j === i ? e.target.value : a)))}
                placeholder="you@yourdomain.com"
              />
            ))}
            {to.length < 3 && (
              <button
                type="button"
                onClick={() => setTo((list) => [...list, ''])}
                className="text-xs text-accent hover:underline"
              >
                + Another address
              </button>
            )}
          </div>
        )}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            {result ? 'Close' : 'Cancel'}
          </Button>
          {!result && (
            <Button onClick={send} disabled={busy || to.every((a) => !a.trim())}>
              <FlaskConical className="h-4 w-4" /> {busy ? 'Sending…' : 'Send test'}
            </Button>
          )}
        </div>
      </div>
    </Modal>
  )
}
