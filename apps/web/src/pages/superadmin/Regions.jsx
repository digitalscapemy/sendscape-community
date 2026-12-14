import { useEffect, useState } from 'react'
import { AlertCircle, CheckCircle2, Clock } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Checkbox, Field, Input, Modal, PageHeader, Select } from '../../components/ui'
import SkeletonGroup, { SkeletonFormCard } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import LoadError from '../../components/LoadError'
import QuotaBar from '../../components/QuotaBar'
import { Flag } from '../../components/RegionSelect'
import Toggle from '../../components/Toggle'
import { formatDateTime } from '../../lib/dates'
import { Link } from 'react-router-dom'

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
        {!r.enabled && <span className="rounded-md bg-surface-2 px-1.5 py-0.5 text-[11px] font-medium text-muted">Closed to new domains</span>}
      </div>

      <NewDomainsSwitch region={r} onSaved={onSaved} />
      {r.send_plane && <SendPlaneSwitch region={r} onSaved={onSaved} />}
      {r.domains > 0 && <RegionDomains region={r} />}
      {r.domains > 0 && <MoveAllDomains region={r} />}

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

// Whether this region takes NEW domains. Domains already here keep sending.
// The default region is always open (it is where everything else falls back).
function NewDomainsSwitch({ region: r, onSaved }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function send(value) {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.patch(`/superadmin/regions/${r.id}`, { accepts_new_domains: value })
      onSaved(data.data)
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not save. Please try again.')
    }
    setBusy(false)
  }

  const followsEnv = r.accepts_new_domains === null || r.accepts_new_domains === undefined

  return (
    <div className="mt-4 flex flex-wrap items-start gap-3 rounded-lg border border-border px-3 py-2.5">
      <Toggle checked={r.enabled} disabled={busy || r.is_default} onChange={(v) => send(v)} />
      <div className="min-w-0 flex-1 text-sm">
        <p className="font-medium text-text">Accept new domains</p>
        <p className="text-muted">
          {r.is_default
            ? 'The default region always accepts new domains.'
            : `${r.enabled ? 'Customers can add domains here.' : 'New domains go to the next closest open region.'} ${(r.domains ?? 0).toLocaleString()} existing domain${r.domains === 1 ? '' : 's'} keep sending here.`}
        </p>
        {!r.is_default && (
          <p className="mt-0.5 text-xs text-muted">
            {followsEnv ? (
              <>Following the server setting ({r.enabled_by_env ? 'open' : 'closed'}).</>
            ) : (
              <>
                Set here.{' '}
                <button type="button" className="text-accent hover:underline disabled:opacity-60" disabled={busy} onClick={() => send(null)}>
                  Use the server setting ({r.enabled_by_env ? 'open' : 'closed'})
                </button>
              </>
            )}
          </p>
        )}
        {error && (
          <p className="mt-1 flex items-center gap-1.5 text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}
      </div>
    </div>
  )
}

// How this region's broadcasts reach SES: straight from this server, or
// through the region's SQS + Lambda send plane (shown only where a cell is
// deployed). The speed limit above paces both; the plane's Lambda pool is
// resized to it automatically.
function SendPlaneSwitch({ region: r, onSaved }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const on = r.send_mode === 'sqs'
  const q = r.send_plane?.queues || {}
  const dlq = q['send-dlq']?.waiting || 0

  async function send(value) {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.patch(`/superadmin/regions/${r.id}`, { send_mode: value ? 'sqs' : 'direct' })
      onSaved(data.data)
      if (data.send_plane_sync?.error) setError(data.send_plane_sync.error)
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not save. Please try again.')
    }
    setBusy(false)
  }

  const depth = (name) => {
    const x = q[name]
    return x ? (x.waiting + x.in_flight).toLocaleString() : '?'
  }

  return (
    <div className="mt-3 flex flex-wrap items-start gap-3 rounded-lg border border-border px-3 py-2.5">
      <Toggle checked={on} disabled={busy} onChange={(v) => send(v)} />
      <div className="min-w-0 flex-1 text-sm">
        <p className="font-medium text-text">Send broadcasts through SQS + Lambda</p>
        <p className="text-muted">
          {on
            ? 'Broadcasts are handed to the queue in this region and sent by Lambda, at the max send rate above.'
            : 'Off: broadcasts are sent straight from this server. Transactional email always is.'}
        </p>
        <p className="mt-0.5 text-xs text-muted">
          Queue {depth('send')} · results {depth('results')} · events {depth('events')}
          {r.send_plane?.stack ? <> · <span className="font-mono">{r.send_plane.stack}</span></> : null}
        </p>
        {dlq > 0 && (
          <p className="mt-1 flex items-center gap-1.5 text-warning">
            <AlertCircle className="h-4 w-4 shrink-0" /> {dlq.toLocaleString()} message{dlq === 1 ? '' : 's'} in the dead-letter queue. Check the sender logs.
          </p>
        )}
        {error && (
          <p className="mt-1 flex items-center gap-1.5 text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}
      </div>
    </div>
  )
}

// Every domain in this region with its owner, paid accounts first: who to
// contact or move when AWS pauses a region. Opens the customer's page, where
// the domain's slide-over has "Move to another region".
function RegionDomains({ region: r }) {
  const [open, setOpen] = useState(false)
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [filter, setFilter] = useState('all')
  const isFree = (d) => (d.user?.plan || 'free') === 'free'
  const shown = (rows || []).filter((d) => filter === 'all' || (filter === 'free' ? isFree(d) : !isFree(d)))

  function toggle() {
    const next = !open
    setOpen(next)
    if (next && rows === null) {
      api
        .get(`/superadmin/regions/${r.id}/domains`)
        .then((res) => setRows(res.data.data))
        .catch(() => setError('Could not load the domains.'))
    }
  }

  return (
    <div className="mt-3">
      <button type="button" onClick={toggle} className="text-sm text-accent hover:underline">
        {open ? 'Hide' : 'Show'} the {r.domains.toLocaleString()} domain{r.domains === 1 ? '' : 's'} in this region
      </button>
      {open && rows && (
        <div className="mt-2 flex flex-wrap gap-1.5">
          {[
            ['all', `All (${rows.length})`],
            ['paid', `Paid (${rows.filter((d) => !isFree(d)).length})`],
            ['free', `Free (${rows.filter(isFree).length})`],
          ].map(([id, text]) => (
            <button
              key={id}
              type="button"
              onClick={() => setFilter(id)}
              className={`rounded-md px-2 py-1 text-xs ${filter === id ? 'bg-accent-soft font-medium text-accent' : 'bg-surface-2 text-muted hover:text-text'}`}
            >
              {text}
            </button>
          ))}
        </div>
      )}
      {open && (
        <div className="mt-2 overflow-x-auto rounded-lg border border-border">
          {error ? (
            <p className="px-3 py-2 text-sm text-danger">{error}</p>
          ) : rows === null ? (
            <p className="px-3 py-2 text-sm text-muted">Loading…</p>
          ) : (
            <table className="w-full min-w-[520px] text-sm">
              <thead>
                <tr className="text-left text-xs text-muted">
                  <th className="px-3 py-1.5 font-medium">Domain</th>
                  <th className="px-3 py-1.5 font-medium">Status</th>
                  <th className="px-3 py-1.5 font-medium">Account</th>
                  <th className="px-3 py-1.5 font-medium">Plan</th>
                </tr>
              </thead>
              <tbody>
                {shown.map((d) => (
                  <tr key={d.id} className="border-t border-border">
                    <td className="px-3 py-2 font-mono text-xs text-text">{d.domain}</td>
                    <td className="px-3 py-2 text-xs text-muted">
                      {d.verification_status}
                      {d.sending_enabled ? '' : ' · not sending'}
                    </td>
                    <td className="px-3 py-2 text-xs">
                      {d.user ? (
                        <Link to={`/superadmin/users/${d.user.id}`} className="text-accent hover:underline">
                          {d.user.email}
                        </Link>
                      ) : (
                        <span className="text-muted">-</span>
                      )}
                      {d.user?.is_paused && <span className="ml-1.5 text-danger">paused</span>}
                    </td>
                    <td className="px-3 py-2 text-xs capitalize text-muted">{d.user?.plan || '-'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      )}
    </div>
  )
}

// Move every domain in this region to another one in one go (AWS paused it).
// Preview first, then one job per domain, two seconds apart. Skips suspended
// or paused accounts and domains with receiving on.
function MoveAllDomains({ region: r }) {
  const [open, setOpen] = useState(false)
  const [targets, setTargets] = useState([])
  const [to, setTo] = useState('')
  const [scope, setScope] = useState('paid')
  const [notify, setNotify] = useState(true)
  const [preview, setPreview] = useState(null)
  const [progress, setProgress] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const base = `/superadmin/regions/${r.id}/move-domains`

  function show() {
    setOpen(true)
    setError('')
    api.get('/superadmin/regions').then((res) => setTargets(res.data.data.filter((x) => x.id !== r.id))).catch(() => {})
    api.get(base).then((res) => setProgress(res.data.data)).catch(() => {})
  }

  // A new choice invalidates the preview.
  useEffect(() => setPreview(null), [to, scope])

  // Poll progress while a run is going.
  const running = progress && (progress.moved || 0) + (progress.failed || 0) + (progress.skipped || 0) < progress.total
  useEffect(() => {
    if (!open || !running) return
    const t = setInterval(() => api.get(base).then((res) => setProgress(res.data.data)).catch(() => {}), 3000)
    return () => clearInterval(t)
  }, [open, running, base])

  async function call(dryRun) {
    setBusy(true)
    setError('')
    try {
      const res = await api.post(base, { to, scope, notify, dry_run: dryRun })
      if (dryRun) setPreview(res.data.data)
      else {
        setPreview(null)
        setProgress(res.data.data.progress)
      }
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Request failed.')
    }
    setBusy(false)
  }

  const label = targets.find((x) => x.id === to)?.label || to
  const done = progress ? (progress.moved || 0) + (progress.failed || 0) + (progress.skipped || 0) : 0

  return (
    <>
      <Button size="sm" variant="secondary" className="mt-3" onClick={show}>
        Move domains to another region…
      </Button>
      <Modal open={open} onClose={() => setOpen(false)} title={`Move domains out of ${r.label}`}>
        <div className="space-y-4">
          <p className="text-sm text-muted">
            Each domain keeps its API keys, SMTP credentials and history. It stops sending until its owner publishes the
            new DNS records; they are emailed them. Suspended or paused accounts and domains with receiving on are left
            where they are.
          </p>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Move to">
              <Select value={to} onChange={(e) => setTo(e.target.value)}>
                <option value="">Pick a region</option>
                {targets.map((x) => (
                  <option key={x.id} value={x.id}>
                    {x.label} ({x.id})
                  </option>
                ))}
              </Select>
            </Field>
            <Field label="Which domains">
              <Select value={scope} onChange={(e) => setScope(e.target.value)}>
                <option value="paid">Paid accounts only</option>
                <option value="free">Free accounts only</option>
                <option value="all">All accounts (paid and free)</option>
              </Select>
            </Field>
          </div>
          <Checkbox checked={notify} onChange={(e) => setNotify(e.target.checked)} label="Email each customer their new records" />

          {preview && (
            <div className="rounded-lg border border-border px-3 py-2 text-sm">
              <p className="text-text">
                {preview.count.toLocaleString()} domain{preview.count === 1 ? '' : 's'} will move to {label}.
              </p>
              <p className="text-xs text-muted">
                Left in place: {preview.skipped.paused_or_suspended} paused/suspended, {preview.skipped.receiving} with receiving on
                {scope === 'paid' ? `, ${preview.skipped.free_plan} on the free plan` : ''}
                {scope === 'free' ? `, ${preview.skipped.paid_plan ?? 0} on a paid plan` : ''}. Takes about{' '}
                {Math.max(1, Math.ceil((preview.count * 2) / 60))} min.
              </p>
            </div>
          )}

          {progress && progress.total > 0 && (
            <div className="rounded-lg bg-surface-2 px-3 py-2 text-sm">
              <p className="text-text">
                {running ? 'Moving' : 'Last run'} to {targets.find((x) => x.id === progress.to)?.label || progress.to}: {done} of {progress.total}
                {' · '}
                {progress.moved || 0} moved, {progress.failed || 0} failed
              </p>
              {(progress.errors || []).length > 0 && (
                <ul className="mt-1 list-disc pl-4 text-xs text-danger">
                  {progress.errors.map((e, i) => (
                    <li key={i}>{e}</li>
                  ))}
                </ul>
              )}
            </div>
          )}

          {error && (
            <p className="flex items-center gap-1.5 text-sm text-danger">
              <AlertCircle className="h-4 w-4 shrink-0" /> {error}
            </p>
          )}

          <div className="flex flex-wrap justify-end gap-2">
            <Button variant="ghost" onClick={() => setOpen(false)}>
              Close
            </Button>
            {preview ? (
              <Button disabled={busy || preview.count === 0 || running} onClick={() => call(false)}>
                {busy ? 'Starting…' : `Move ${preview.count.toLocaleString()} domain${preview.count === 1 ? '' : 's'}`}
              </Button>
            ) : (
              <Button variant="secondary" disabled={busy || !to || running} onClick={() => call(true)}>
                {busy ? 'Checking…' : 'Preview'}
              </Button>
            )}
          </div>
        </div>
      </Modal>
    </>
  )
}
