import { useEffect, useState } from 'react'
import { AlertCircle, CheckCircle2, Clock } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Field, Input, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonFormCard } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import LoadError from '../../components/LoadError'
import QuotaBar from '../../components/QuotaBar'
import { Flag } from '../../components/RegionSelect'
import { formatDateTime } from '../../lib/dates'

// Per sending region: what 1,000 emails cost us and the SES limits every send
// is paced to. Over a limit nothing is refused - transactional mail waits a
// moment or is queued and sent as soon as there is room; broadcasts slow down.
export default function SuperadminRegions() {
  const [regions, setRegions] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!regions)

  function load() {
    setLoadError(null)
    api.get('/superadmin/regions').then((r) => setRegions(r.data.data)).catch(setLoadError)
  }
  useEffect(load, [])

  // Live usage + the queue: refresh while the page is open.
  useEffect(() => {
    const t = setInterval(() => {
      api.get('/superadmin/regions').then((r) => setRegions(r.data.data)).catch(() => {})
    }, 15000)
    return () => clearInterval(t)
  }, [])

  return (
    <div>
      <PageHeader
        title="Regions"
        description="Over a limit, emails are never rejected: they wait in the queue until there is room."
      />

      {loadError && !regions ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonFormCard />
            <SkeletonFormCard />
          </SkeletonGroup>
        )
      ) : (
        <div className="space-y-4">
          {regions.map((r) => (
            <RegionCard key={r.id} region={r} onSaved={setRegions} />
          ))}
        </div>
      )}
    </div>
  )
}

const FIELDS = ['cost_per_1000_usd', 'max_send_rate', 'max_24h_send', 'transactional_reserve_percent']

function toForm(r) {
  return Object.fromEntries(FIELDS.map((k) => [k, r[k] === null || r[k] === undefined ? '' : String(r[k])]))
}

function RegionCard({ region: r, onSaved }) {
  const [form, setForm] = useState(() => toForm(r))
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const saved = toForm(r)
  const dirty = FIELDS.some((k) => form[k] !== saved[k])

  // Keep the form in step with polled data unless the operator is editing.
  useEffect(() => {
    if (!dirty) setForm(toForm(r))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [r])

  async function save() {
    setBusy(true)
    setError('')
    setNotice('')
    const payload = {
      cost_per_1000_usd: form.cost_per_1000_usd === '' ? null : Number(form.cost_per_1000_usd),
      max_send_rate: form.max_send_rate === '' ? null : Number(form.max_send_rate),
      max_24h_send: form.max_24h_send === '' ? null : Number(form.max_24h_send),
      transactional_reserve_percent: form.transactional_reserve_percent === '' ? 10 : Number(form.transactional_reserve_percent),
    }
    try {
      const { data } = await api.patch(`/superadmin/regions/${r.id}`, payload)
      onSaved(data.data)
      const next = data.data.find((x) => x.id === r.id)
      if (next) setForm(toForm(next))
      setNotice('Saved. Sends use the new limits within a minute.')
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not save. Please try again.')
    }
    setBusy(false)
  }

  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value })

  return (
    <Card className="p-5">
      <div className="flex flex-wrap items-center gap-2">
        <Flag code={r.flag} />
        <h2 className="text-sm font-semibold text-text">{r.label}</h2>
        <span className="font-mono text-xs text-muted">{r.id}</span>
        {r.is_default && <span className="rounded-md bg-accent-soft px-1.5 py-0.5 text-[11px] font-medium text-accent">Default</span>}
        {!r.enabled && <span className="rounded-md bg-surface-2 px-1.5 py-0.5 text-[11px] font-medium text-muted">Not offered yet</span>}
      </div>

      <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Field label="Cost per 1,000 emails (USD)" hint="From your AWS bill. Feeds the profit report.">
          <Input type="number" min="0" step="0.0001" placeholder="e.g. 0.10" value={form.cost_per_1000_usd} onChange={set('cost_per_1000_usd')} />
        </Field>
        <Field label="Max send rate (per second)" hint="From SES > Account dashboard in this region. Blank = not enforced.">
          <Input type="number" min="1" placeholder="e.g. 14" value={form.max_send_rate} onChange={set('max_send_rate')} />
        </Field>
        <Field label="Max per 24 hours" hint="From the same SES dashboard. Blank = not enforced.">
          <Input type="number" min="1" placeholder="e.g. 50000" value={form.max_24h_send} onChange={set('max_24h_send')} />
        </Field>
        <Field label="Kept for transactional (%)" hint="Broadcasts and automations can't use this share.">
          <Input type="number" min="0" max="90" value={form.transactional_reserve_percent} onChange={set('transactional_reserve_percent')} />
        </Field>
      </div>

      {(r.max_24h_send || r.max_send_rate) && (
        <div className="mt-5 grid gap-4 sm:grid-cols-2">
          {r.max_24h_send ? (
            <QuotaBar label="Sent in the last 24 hours" used={r.usage.sent_24h} limit={r.max_24h_send} />
          ) : (
            <div className="text-sm text-muted">Sent in the last 24 hours: not counted (no 24-hour limit set).</div>
          )}
          <div className="text-sm text-muted">
            Broadcasts may use up to{' '}
            <span className="text-text">
              {r.bulk_limits.rate ? `${r.bulk_limits.rate.toLocaleString()}/s` : 'any rate'}
              {' · '}
              {r.bulk_limits.daily ? `${r.bulk_limits.daily.toLocaleString()} per 24h` : 'no daily cap'}
            </span>
            .
          </div>
        </div>
      )}

      {r.queued.messages > 0 && (
        <p className="mt-4 flex items-start gap-1.5 rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">
          <Clock className="mt-0.5 h-4 w-4 shrink-0" />
          <span>
            {r.queued.messages.toLocaleString()} email{r.queued.messages === 1 ? '' : 's'} ({r.queued.recipients.toLocaleString()} recipients)
            waiting for room{r.queued.oldest_at ? `, oldest from ${formatDateTime(r.queued.oldest_at)}` : ''}. Raise the SES
            quota in AWS, then update the limits here.
          </span>
        </p>
      )}

      <div className="mt-4 flex flex-wrap items-center gap-3">
        <Button size="sm" disabled={busy || !dirty} onClick={save}>
          {busy ? 'Saving…' : 'Save'}
        </Button>
        {notice && (
          <span className="flex items-center gap-1.5 text-sm text-success">
            <CheckCircle2 className="h-4 w-4 shrink-0" /> {notice}
          </span>
        )}
        {error && (
          <span className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </span>
        )}
      </div>
    </Card>
  )
}
