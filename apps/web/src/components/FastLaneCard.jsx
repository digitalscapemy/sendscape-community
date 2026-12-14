import { useEffect, useState } from 'react'
import { Zap } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, Field, Input, Modal, Select } from './ui'
import StatusPill from './StatusPill'
import { formatDate } from '../lib/dates'

const textarea =
  'w-full rounded-lg border border-border bg-bg px-3 py-2 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-accent/40'

const USE_CASES = [
  ['transactional', 'Transactional (codes, receipts, password resets)'],
  ['notifications', 'Notifications (orders, shipping, account activity)'],
  ['marketing', 'Newsletters or marketing to an opt-in list'],
  ['other', 'Something else'],
]

const PILL = {
  pending: { status: 'pending', label: 'In review' },
  approved: { status: 'enabled', label: 'On' },
  rejected: { status: 'declined', label: 'Not approved' },
  revoked: { status: 'paused', label: 'Switched off' },
  withdrawn: { status: 'disabled', label: 'Withdrawn' },
}

// Per-domain fast lane (backend App\Services\FastLane). Paid plans request it
// with evidence; Sendscape reviews it. The "What is fast lane?" note is the
// customer-facing definition - keep it in step with the service docblock.
export default function FastLaneCard({ domain, canWrite }) {
  const [state, setState] = useState(null)
  const [open, setOpen] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    let live = true
    api
      .get(`/domains/${domain.id}/fast-lane`)
      .then((r) => live && setState(r.data.data))
      .catch(() => live && setState(null))
    return () => {
      live = false
    }
  }, [domain.id])

  if (!state) return null

  const req = state.request
  const on = !!state.fast_lane_at
  const pending = req?.status === 'pending'
  const blockers = state.blockers || []
  const canRequest = canWrite && !on && !pending && blockers.length === 0

  async function withdraw() {
    setError('')
    setBusy(true)
    try {
      const r = await api.delete(`/domains/${domain.id}/fast-lane`)
      setState(r.data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not withdraw the request.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="mt-6 p-5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="flex items-center gap-2 text-sm font-semibold text-text">
          <Zap className="h-4 w-4 text-accent" /> Fast lane
        </h3>
        {on ? <StatusPill status="enabled" label="On" /> : req && <StatusPill {...PILL[req.status]} />}
      </div>

      <div className="mt-3 rounded-lg border border-border bg-surface-2/50 p-3 text-sm">
        <div className="font-medium text-text">What is fast lane?</div>
        <p className="mt-1 text-muted">
          Fast lane sends this domain&apos;s email as fast as possible. Your API and SMTP sends are accepted instantly
          (your app never waits for delivery) and handed to dedicated sending workers, and large sends go out in one go
          instead of being released in waves while we check bounces. Your plan&apos;s limits and our sending capacity
          still apply. It is for senders with clean, permission-based lists: we review each request, and it switches off
          automatically if your account goes under review.
        </p>
      </div>

      {on && (
        <p className="mt-3 text-sm text-muted">
          On since {formatDate(state.fast_lane_at)}. Keep bounces and complaints low to keep it.
        </p>
      )}

      {!on && pending && (
        <div className="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm">
          <span className="text-muted">Requested {formatDate(req.created_at)}. We will email you when it is reviewed.</span>
          {canWrite && (
            <Button size="sm" variant="ghost" disabled={busy} onClick={withdraw}>
              Withdraw request
            </Button>
          )}
        </div>
      )}

      {!on && req?.status === 'rejected' && req.review_note && (
        <div className="mt-3 rounded-lg bg-warning-soft px-3 py-2 text-sm text-text">
          <span className="font-medium">Not approved:</span> {req.review_note}
        </div>
      )}
      {!on && req?.status === 'revoked' && req.revoke_reason && (
        <div className="mt-3 rounded-lg bg-warning-soft px-3 py-2 text-sm text-text">
          <span className="font-medium">Switched off:</span> {req.revoke_reason}
        </div>
      )}

      {!on && !pending && blockers.length > 0 && (
        <ul className="mt-3 list-disc space-y-1 pl-5 text-sm text-muted">
          {blockers.map((b) => (
            <li key={b}>{b}</li>
          ))}
        </ul>
      )}

      {error && <p className="mt-3 text-sm text-danger">{error}</p>}

      {!on && !pending && (
        <div className="mt-4">
          <Button size="sm" disabled={!canRequest} onClick={() => setOpen(true)}>
            {req && ['rejected', 'revoked', 'withdrawn'].includes(req.status) ? 'Request again' : 'Request fast lane'}
          </Button>
        </div>
      )}

      <RequestModal
        open={open}
        domain={domain}
        onClose={() => setOpen(false)}
        onSent={(s) => {
          setState(s)
          setOpen(false)
        }}
      />
    </Card>
  )
}

function RequestModal({ open, domain, onClose, onSent }) {
  const [form, setForm] = useState({
    use_case: 'transactional',
    use_case_detail: '',
    daily_volume: '',
    peak_per_hour: '',
    list_source: '',
    unsubscribe: '',
    website_url: '',
    sample_subject: '',
    sample_body: '',
  })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))
  const err = (k) => fieldErrors[k]?.[0] && <p className="mt-1 text-xs text-danger">{fieldErrors[k][0]}</p>

  async function submit(e) {
    e.preventDefault()
    setError('')
    setFieldErrors({})
    setBusy(true)
    try {
      const r = await api.post(`/domains/${domain.id}/fast-lane`, {
        ...form,
        daily_volume: Number(form.daily_volume) || 0,
        peak_per_hour: Number(form.peak_per_hour) || 0,
      })
      onSent(r.data.data)
    } catch (ex) {
      setFieldErrors(ex.response?.data?.errors || {})
      setError(ex.response?.data?.message || 'Could not send the request.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={onClose} title={`Request fast lane for ${domain.domain}`} size="lg">
      <p className="mb-4 text-sm text-muted">
        Tell us what you send and to whom. We review every request by hand, usually within one business day, and email
        you the answer. Be specific - vague answers are not approved.
      </p>
      {error && <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <form onSubmit={submit} className="space-y-4">
        <Field label="What do you send from this domain?">
          <Select value={form.use_case} onChange={set('use_case')}>
            {USE_CASES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Describe it" hint="Your product, who receives these emails and why they expect them.">
          <textarea className={`${textarea} min-h-[80px]`} value={form.use_case_detail} onChange={set('use_case_detail')} maxLength={2000} required />
        </Field>
        {err('use_case_detail')}
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Emails per day">
            <Input type="number" min="1" value={form.daily_volume} onChange={set('daily_volume')} required />
          </Field>
          <Field label="Peak emails per hour">
            <Input type="number" min="1" value={form.peak_per_hour} onChange={set('peak_per_hour')} required />
          </Field>
        </div>
        <Field label="How did these people get on your list?" hint="Signed up on your site, bought from you, opted in at checkout... Bought or scraped lists are never approved.">
          <textarea className={`${textarea} min-h-[70px]`} value={form.list_source} onChange={set('list_source')} maxLength={2000} required />
        </Field>
        {err('list_source')}
        <Field label="How can recipients stop these emails?">
          <Input value={form.unsubscribe} onChange={set('unsubscribe')} maxLength={1000} required placeholder="Unsubscribe link in every email, account settings..." />
        </Field>
        {err('unsubscribe')}
        <Field label="Website">
          <Input type="url" value={form.website_url} onChange={set('website_url')} maxLength={500} required placeholder="https://" />
        </Field>
        {err('website_url')}
        <Field label="Sample email: subject">
          <Input value={form.sample_subject} onChange={set('sample_subject')} maxLength={255} required />
        </Field>
        <Field label="Sample email: body" hint="Paste a real email you send (HTML or text).">
          <textarea className={`${textarea} min-h-[120px] font-mono text-xs`} value={form.sample_body} onChange={set('sample_body')} maxLength={20000} required />
        </Field>
        {err('sample_body')}
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy}>
            Send request
          </Button>
        </div>
      </form>
    </Modal>
  )
}
