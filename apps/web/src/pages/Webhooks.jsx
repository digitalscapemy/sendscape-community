import { useEffect, useState } from 'react'
import { KeyRound, Pencil, Play, Plus, RotateCw, Trash2, Webhook } from 'lucide-react'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { Button, Card, EmptyState, Field, Input, Modal, PageHeader } from '../components/ui'
import StatusPill from '../components/StatusPill'
import Toggle from '../components/Toggle'
import SlideOver from '../components/SlideOver'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import { formatDateTimeShort } from '../lib/dates'
import { RevealOnce } from './ApiKeys'

// Everything an endpoint can subscribe to. Mirrors WebhookEndpoint::EVENTS
// on the backend, which is what actually validates the list.
const EVENTS = [
  { key: 'email.sent', label: 'Sent', hint: 'Accepted by the mail servers' },
  { key: 'email.delivered', label: 'Delivered', hint: 'The receiving server took it' },
  { key: 'email.delivery_delayed', label: 'Delayed', hint: 'Temporarily refused - the provider is retrying' },
  { key: 'email.bounced', label: 'Bounced', hint: 'Permanently refused - address suppressed' },
  { key: 'email.complained', label: 'Complained', hint: 'Marked as spam - address suppressed' },
  { key: 'email.failed', label: 'Failed', hint: 'The mail provider returned an error' },
  { key: 'email.opened', label: 'Opened', hint: 'Needs open tracking on the sending domain' },
  { key: 'email.clicked', label: 'Clicked', hint: 'Needs click tracking on the sending domain' },
  { key: 'email.received', label: 'Received', hint: 'Mail arrived on a domain with receiving on' },
  { key: 'suppression.created', label: 'Suppression added', hint: 'Automatic or manual' },
  { key: 'suppression.deleted', label: 'Suppression removed', hint: '' },
]

const EMPTY_FORM = { url: '', description: '', events: ['email.delivered', 'email.bounced', 'email.complained'] }

export default function Webhooks() {
  const { account, can } = useAuth()
  const canWrite = can('webhooks.write')
  const [endpoints, setEndpoints] = useState(null)
  const [editing, setEditing] = useState(null) // null | 'new' | endpoint
  const [form, setForm] = useState(EMPTY_FORM)
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)
  const [secret, setSecret] = useState(null)
  const [secretTitle, setSecretTitle] = useState('')
  const [testResults, setTestResults] = useState({})
  const [testing, setTesting] = useState(null)
  const [viewing, setViewing] = useState(null) // endpoint whose deliveries are open
  const [deliveries, setDeliveries] = useState(null)
  const [retrying, setRetrying] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!endpoints)

  const limit = account?.webhook_limit ?? 1
  const atLimit = (endpoints?.length ?? 0) >= limit

  function load() {
    setLoadError(null)
    api
      .get('/webhooks')
      .then((r) => setEndpoints(r.data.data))
      .catch(setLoadError)
  }
  useEffect(load, [])

  function openCreate() {
    setForm(EMPTY_FORM)
    setFormError('')
    setEditing('new')
  }

  function openEdit(endpoint) {
    setForm({ url: endpoint.url, description: endpoint.description || '', events: endpoint.events })
    setFormError('')
    setEditing(endpoint)
  }

  function toggleEvent(key) {
    setForm((f) => ({
      ...f,
      events: f.events.includes(key) ? f.events.filter((e) => e !== key) : [...f.events, key],
    }))
  }

  async function save(e) {
    e.preventDefault()
    setFormError('')
    setBusy(true)
    try {
      if (editing === 'new') {
        const { data } = await api.post('/webhooks', form)
        setSecretTitle('Copy your signing secret')
        setSecret(data.secret)
      } else {
        await api.patch(`/webhooks/${editing.id}`, form)
      }
      setEditing(null)
      load()
    } catch (err) {
      const errs = err.response?.data?.errors
      setFormError(errs ? Object.values(errs)[0][0] : err.response?.data?.message || 'Could not save the endpoint.')
    } finally {
      setBusy(false)
    }
  }

  async function setEnabled(endpoint, enabled) {
    await api.patch(`/webhooks/${endpoint.id}`, { enabled })
    load()
  }

  async function remove(endpoint) {
    if (!confirm(`Delete the endpoint ${endpoint.url}? Its delivery history goes with it.`)) return
    await api.delete(`/webhooks/${endpoint.id}`)
    load()
  }

  async function sendTest(endpoint) {
    setTesting(endpoint.id)
    try {
      const { data } = await api.post(`/webhooks/${endpoint.id}/test`)
      setTestResults((r) => ({ ...r, [endpoint.id]: data.data }))
    } catch (err) {
      setTestResults((r) => ({ ...r, [endpoint.id]: { ok: false, error: err.response?.data?.message || 'Request failed' } }))
    } finally {
      setTesting(null)
    }
  }

  async function rotate(endpoint) {
    if (!confirm('Rotate the signing secret? Deliveries signed with the old secret will stop verifying immediately.')) return
    const { data } = await api.post(`/webhooks/${endpoint.id}/rotate-secret`)
    setSecretTitle('Copy your new signing secret')
    setSecret(data.secret)
  }

  async function openDeliveries(endpoint) {
    setViewing(endpoint)
    setDeliveries(null)
    const { data } = await api.get(`/webhooks/${endpoint.id}/deliveries`)
    setDeliveries(data)
  }

  async function retry(delivery) {
    setRetrying(delivery.id)
    try {
      await api.post(`/webhooks/${viewing.id}/deliveries/${delivery.id}/retry`)
      const { data } = await api.get(`/webhooks/${viewing.id}/deliveries`)
      setDeliveries(data)
      load()
    } finally {
      setRetrying(null)
    }
  }

  if (loadError && !endpoints) return <LoadError error={loadError} onRetry={load} />

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action description={false} />
        <SkeletonList rows={2} />
      </SkeletonGroup>
    )
  }

  return (
    <div>
      <PageHeader
        title="Webhooks"
        action={
          canWrite && (
            <Button onClick={openCreate} disabled={atLimit} title={atLimit ? `Your plan allows ${limit} endpoint${limit === 1 ? '' : 's'}` : undefined}>
              <Plus className="h-4 w-4" /> Add endpoint
            </Button>
          )
        }
      />

      <p className="mb-4 text-xs text-muted">
        {endpoints.length} of {limit} endpoint{limit === 1 ? '' : 's'} used
        {atLimit && ' - upgrade your plan to add more'}.{' '}
        <a href="/docs/webhooks" target="_blank" rel="noopener" className="text-accent hover:underline">
          How to verify signatures
        </a>
      </p>

      {endpoints.length === 0 ? (
        <EmptyState
          icon={Webhook}
          title="No webhook endpoints"
          description="Add an HTTPS URL and we will POST signed events - delivered, bounced, complained and more - as they happen."
          action={canWrite && <Button onClick={openCreate}>Add endpoint</Button>}
        />
      ) : (
        <Card>
          <ul className="divide-y divide-border">
            {endpoints.map((ep) => {
              const test = testResults[ep.id]
              return (
                <li key={ep.id} className="px-5 py-4">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="break-all font-mono text-sm text-text">{ep.url}</span>
                        <StatusPill status={ep.enabled ? 'enabled' : 'disabled'} />
                        {ep.failure_streak > 0 && (
                          <span className="text-xs text-warning">{ep.failure_streak} consecutive failure{ep.failure_streak === 1 ? '' : 's'}</span>
                        )}
                      </div>
                      {ep.description && <div className="mt-0.5 text-sm text-muted">{ep.description}</div>}
                      <div className="mt-1.5 flex flex-wrap gap-1">
                        {ep.events.map((e) => (
                          <span key={e} className="rounded-md bg-surface-2 px-1.5 py-0.5 font-mono text-[11px] text-muted">
                            {e}
                          </span>
                        ))}
                      </div>
                      <div className="mt-1 text-xs text-muted">
                        {ep.last_success_at ? `Last success ${formatDateTimeShort(ep.last_success_at)}` : 'No successful delivery yet'}
                        {ep.disabled_at ? ` · Disabled ${formatDateTimeShort(ep.disabled_at)} after repeated failures` : ''}
                      </div>
                      {test && (
                        <div className={`mt-2 text-xs ${test.ok ? 'text-success' : 'text-danger'}`}>
                          {test.ok
                            ? `Test delivered - HTTP ${test.status_code} in ${test.response_ms} ms`
                            : `Test failed - ${test.error}${test.response_ms ? ` (${test.response_ms} ms)` : ''}`}
                        </div>
                      )}
                    </div>
                    {canWrite && <Toggle checked={ep.enabled} onChange={(v) => setEnabled(ep, v)} />}
                  </div>
                  <div className="mt-3 flex flex-wrap gap-2">
                    <Button variant="outline" size="sm" onClick={() => openDeliveries(ep)}>
                      Deliveries
                    </Button>
                    {canWrite && (
                      <>
                        <Button variant="outline" size="sm" onClick={() => sendTest(ep)} disabled={testing === ep.id}>
                          <Play className="h-3.5 w-3.5" /> {testing === ep.id ? 'Sending…' : 'Send test'}
                        </Button>
                        <Button variant="outline" size="sm" onClick={() => openEdit(ep)}>
                          <Pencil className="h-3.5 w-3.5" /> Edit
                        </Button>
                        <Button variant="outline" size="sm" onClick={() => rotate(ep)}>
                          <KeyRound className="h-3.5 w-3.5" /> Rotate secret
                        </Button>
                        <button onClick={() => remove(ep)} className="ml-auto text-muted hover:text-danger" title="Delete">
                          <Trash2 className="h-4 w-4" />
                        </button>
                      </>
                    )}
                  </div>
                </li>
              )
            })}
          </ul>
        </Card>
      )}

      <Modal open={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? 'Add webhook endpoint' : 'Edit webhook endpoint'}>
        <form onSubmit={save} className="space-y-4">
          {formError && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{formError}</div>}
          <Field label="Endpoint URL" hint="HTTPS only, on a public hostname. We POST JSON and expect any 2xx.">
            <Input value={form.url} onChange={(e) => setForm({ ...form, url: e.target.value })} placeholder="https://example.com/webhooks/sendscape" autoFocus />
          </Field>
          <Field label="Description" hint="Optional - where this goes">
            <Input value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} placeholder="Production CRM" />
          </Field>
          <Field label="Events">
            <div className="space-y-1.5">
              {EVENTS.map((ev) => (
                <label key={ev.key} className="flex cursor-pointer items-start gap-2 text-sm">
                  <input
                    type="checkbox"
                    checked={form.events.includes(ev.key)}
                    onChange={() => toggleEvent(ev.key)}
                    className="mt-0.5 h-4 w-4 accent-accent"
                  />
                  <span>
                    <span className="font-mono text-xs text-text">{ev.key}</span>
                    <span className="text-muted"> - {ev.label}{ev.hint ? `: ${ev.hint}` : ''}</span>
                  </span>
                </label>
              ))}
            </div>
          </Field>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setEditing(null)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy || !form.url || form.events.length === 0}>
              {busy ? 'Saving…' : editing === 'new' ? 'Create' : 'Save'}
            </Button>
          </div>
        </form>
      </Modal>

      <RevealOnce
        open={!!secret}
        onClose={() => setSecret(null)}
        title={secretTitle}
        note="This is the only time you'll see this secret. Use it to verify the Sendscape-Signature header on every delivery."
        value={secret}
      />

      <SlideOver open={!!viewing} onClose={() => setViewing(null)} title="Deliveries">
        {viewing && (
          <div className="space-y-3">
            <div className="break-all font-mono text-xs text-muted">{viewing.url}</div>
            {!deliveries ? (
              <div className="text-sm text-muted">Loading…</div>
            ) : deliveries.data.length === 0 ? (
              <div className="text-sm text-muted">No deliveries yet. Send a test, or send an email.</div>
            ) : (
              deliveries.data.map((d) => (
                <details key={d.id} className="rounded-lg border border-border bg-bg p-3">
                  <summary className="flex cursor-pointer flex-wrap items-center gap-2 text-sm">
                    <span className="font-mono text-xs text-text">{d.event}</span>
                    <StatusPill status={d.status} />
                    <span className="text-xs text-muted">
                      {d.attempts} attempt{d.attempts === 1 ? '' : 's'}
                      {d.response_code ? ` · HTTP ${d.response_code}` : ''}
                      {d.response_ms != null ? ` · ${d.response_ms} ms` : ''}
                    </span>
                    <span className="ml-auto text-xs text-muted">{formatDateTimeShort(d.created_at)}</span>
                  </summary>
                  {d.last_error && <div className="mt-2 text-xs text-danger">{d.last_error}</div>}
                  {d.next_attempt_at && d.status === 'pending' && (
                    <div className="mt-1 text-xs text-muted">Next attempt {formatDateTimeShort(d.next_attempt_at)}</div>
                  )}
                  <pre className="mt-2 max-h-64 overflow-auto rounded-md bg-surface p-2 font-mono text-[11px] text-text">
                    {JSON.stringify(d.payload, null, 2)}
                  </pre>
                  {canWrite && d.status !== 'delivered' && (
                    <Button variant="outline" size="sm" className="mt-2" onClick={() => retry(d)} disabled={retrying === d.id || !viewing.enabled}>
                      <RotateCw className="h-3.5 w-3.5" /> {retrying === d.id ? 'Retrying…' : 'Retry now'}
                    </Button>
                  )}
                </details>
              ))
            )}
          </div>
        )}
      </SlideOver>
    </div>
  )
}
