import { useEffect, useState } from 'react'
import { Plus, Radio, Send, Trash2, X } from 'lucide-react'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { Button, Card, EmptyState, Field, Input, Modal, PageHeader, Select, Spinner } from '../components/ui'
import SkeletonGroup, { SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import Pager from '../components/Pager'
import TableCard, { STICKY_HEAD } from '../components/TableCard'
import usePerPage from '../lib/usePerPage'
import { formatDateTimeShort } from '../lib/dates'
import { BUILT_IN_EVENTS } from '../lib/automation'
import { SANDBOX_DOMAIN } from '../lib/snippets'

const TYPES = ['string', 'number', 'boolean', 'date']

// Events are what start (and resume) automations. Defining one is optional -
// sending an unknown name works - but a definition gives the canvas a picker
// and payload fields, and makes the API reject a payload of the wrong shape.
export default function Events() {
  const { can } = useAuth()
  const canWrite = can('automations.write')
  const [data, setData] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const [editing, setEditing] = useState(null) // null | {} (new) | definition
  const [sending, setSending] = useState(false)
  const [logKey, setLogKey] = useState(0)
  const gate = useSkeletonGate(!!data)

  function load() {
    setLoadError(null)
    api.get('/events').then((r) => setData(r.data)).catch(setLoadError)
  }
  useEffect(load, [])

  async function remove(def) {
    if (!window.confirm(`Delete the "${def.name}" definition? Automations using it keep working; payloads are no longer validated.`)) return
    await api.delete(`/events/${def.id}`)
    load()
  }

  return (
    <div>
      <PageHeader
        title="Events"
        description="What your app tells Sendscape - each one can start or resume an automation for a contact"
        action={
          canWrite && (
            <div className="flex gap-2">
              <Button variant="outline" onClick={() => setSending(true)}>
                <Send className="h-4 w-4" /> Send test event
              </Button>
              <Button onClick={() => setEditing({})}>
                <Plus className="h-4 w-4" /> New event
              </Button>
            </div>
          )
        }
      />

      {loadError && !data ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={3} rows={4} />
          </SkeletonGroup>
        )
      ) : (
        <div className="space-y-6">
          <Card className="overflow-hidden">
            <div className="border-b border-border px-5 py-3 text-sm font-medium text-text">Defined events</div>
            {data.data.length === 0 && data.undefined.length === 0 ? (
              <EmptyState
                className="m-5 py-10"
                icon={Radio}
                title="No events yet"
                description="Send one from your app with POST /v1/events/send, or define one here to describe its payload."
              />
            ) : (
              <ul className="divide-y divide-border">
                {data.data.map((def) => (
                  <li key={def.id} className="flex items-center gap-3 px-5 py-3">
                    <div className="min-w-0 flex-1">
                      <div className="truncate font-mono text-sm text-text">{def.name}</div>
                      <div className="truncate text-xs text-muted">
                        {def.schema && Object.keys(def.schema).length
                          ? Object.entries(def.schema).map(([k, t]) => `${k}: ${t}`).join(' · ')
                          : 'No schema - any payload'}
                      </div>
                    </div>
                    {canWrite && (
                      <>
                        <Button variant="ghost" size="sm" onClick={() => setEditing(def)}>
                          Edit
                        </Button>
                        <Button variant="ghost" size="sm" onClick={() => remove(def)} aria-label={`Delete ${def.name}`}>
                          <Trash2 className="h-4 w-4" />
                        </Button>
                      </>
                    )}
                  </li>
                ))}
                {data.undefined.map((name) => (
                  <li key={name} className="flex items-center gap-3 px-5 py-3">
                    <div className="min-w-0 flex-1">
                      <div className="truncate font-mono text-sm text-text">{name}</div>
                      <div className="text-xs text-muted">Used but not defined</div>
                    </div>
                    {canWrite && (
                      <Button variant="ghost" size="sm" onClick={() => setEditing({ name })}>
                        Define
                      </Button>
                    )}
                  </li>
                ))}
              </ul>
            )}
            <div className="border-t border-border px-5 py-3 text-xs text-muted">
              Built in:{' '}
              {Object.entries(BUILT_IN_EVENTS).map(([name, label], i) => (
                <span key={name}>
                  {i > 0 && ' · '}
                  {label} <span className="font-mono">({name})</span>
                </span>
              ))}
            </div>
          </Card>

          <EventLog key={logKey} />
        </div>
      )}

      <DefinitionModal
        value={editing}
        onClose={() => setEditing(null)}
        onSaved={() => {
          setEditing(null)
          load()
        }}
      />
      <SendModal
        open={sending}
        events={data?.data || []}
        onClose={() => setSending(false)}
        onSent={() => {
          setSending(false)
          setLogKey((k) => k + 1)
        }}
      />
    </div>
  )
}

function EventLog() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('event-log', 25)
  const [error, setError] = useState(null)
  const [open, setOpen] = useState(null)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    api
      .get('/events/log', { params: { page: pageNum, per_page: perPage } })
      .then((r) => setPage(r.data))
      .catch(setError)
  }, [pageNum, perPage, attempt])

  if (error?.response?.status === 403) return <p className="text-sm text-muted">The event log needs access to contacts.</p>
  if (error) {
    return (
      <LoadError
        error={error}
        title="Could not load the event log"
        onRetry={() => {
          setError(null)
          setAttempt((n) => n + 1)
        }}
      />
    )
  }
  if (!page) {
    return (
      <div className="flex justify-center py-8">
        <Spinner />
      </div>
    )
  }

  return (
    <div>
      <div className="mb-2 text-sm font-medium text-text">Recent events</div>
      {page.data.length === 0 ? (
        <p className="rounded-xl border border-dashed border-border px-5 py-8 text-center text-sm text-muted">Nothing received yet.</p>
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Event</th>
                  <th className="px-5 py-2.5 font-medium">Contact</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Source</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Received</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((e) => (
                  <tr key={e.id} onClick={() => setOpen(e)} className="cursor-pointer hover:bg-surface-2">
                    <td className="max-w-[14rem] truncate px-5 py-3 font-mono text-xs text-text">{e.name}</td>
                    <td className="max-w-[14rem] truncate px-5 py-3 text-xs text-muted">{e.email || '-'}</td>
                    <td className="hidden px-5 py-3 text-xs text-muted sm:table-cell">{e.source}</td>
                    <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">{formatDateTimeShort(e.occurred_at)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </TableCard>
          <Pager
            page={page}
            perPage={perPage}
            onPerPage={(v) => {
              setPerPage(v)
              setPageNum(1)
            }}
            onPage={setPageNum}
            noun={['event', 'events']}
          />
        </>
      )}
      <Modal open={!!open} onClose={() => setOpen(null)} title={open?.name}>
        {open && (
          <div className="space-y-2">
            <div className="text-xs text-muted">
              {open.email} · {formatDateTimeShort(open.occurred_at)} · {open.source}
            </div>
            <pre className="max-h-80 overflow-auto rounded-lg bg-surface-2 p-3 font-mono text-xs text-text">
              {JSON.stringify(open.payload, null, 2)}
            </pre>
          </div>
        )}
      </Modal>
    </div>
  )
}

function DefinitionModal({ value, onClose, onSaved }) {
  const isNew = value && !value.id
  const [name, setName] = useState('')
  const [rows, setRows] = useState([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!value) return
    setName(value.name || '')
    setRows(Object.entries(value.schema || {}))
    setError('')
  }, [value])

  async function save() {
    const schema = Object.fromEntries(rows.filter(([k]) => k.trim()).map(([k, t]) => [k.trim(), t]))
    setBusy(true)
    setError('')
    try {
      if (isNew) await api.post('/events', { name: name.trim(), schema })
      else await api.patch(`/events/${value.id}`, { schema })
      onSaved()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not save.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!value} onClose={onClose} title={isNew ? 'New event' : value?.name}>
      <div className="space-y-4">
        {isNew && (
          <Field label="Name" hint='Dot notation reads well: "user.created", "order.paid".'>
            <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="order.paid" className="font-mono" />
          </Field>
        )}
        <div>
          <div className="mb-1.5 text-sm font-medium text-text">Payload schema</div>
          <p className="mb-2 text-xs text-muted">Optional. Listed fields are checked and converted to their type; others pass through.</p>
          <div className="space-y-2">
            {rows.map(([k, t], i) => (
              <div key={i} className="flex gap-1.5">
                <Input
                  value={k}
                  onChange={(e) => setRows(rows.map((r, j) => (j === i ? [e.target.value.replace(/[^A-Za-z0-9_]/g, '_'), r[1]] : r)))}
                  placeholder="field"
                  className="font-mono"
                />
                <Select value={t} onChange={(e) => setRows(rows.map((r, j) => (j === i ? [r[0], e.target.value] : r)))} className="w-32">
                  {TYPES.map((x) => (
                    <option key={x} value={x}>
                      {x}
                    </option>
                  ))}
                </Select>
                <button
                  type="button"
                  aria-label="Remove field"
                  onClick={() => setRows(rows.filter((_, j) => j !== i))}
                  className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-surface-2 hover:text-text"
                >
                  <X className="h-4 w-4" />
                </button>
              </div>
            ))}
            <Button variant="outline" size="sm" onClick={() => setRows([...rows, ['', 'string']])}>
              <Plus className="h-4 w-4" /> Add field
            </Button>
          </div>
        </div>
        {error && <p className="text-sm text-danger">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={save} disabled={busy || (isNew && !name.trim())}>
            Save
          </Button>
        </div>
      </div>
    </Modal>
  )
}

function SendModal({ open, events, onClose, onSent }) {
  const [event, setEvent] = useState('')
  const [email, setEmail] = useState(`delivered@${SANDBOX_DOMAIN}`)
  const [payload, setPayload] = useState('{}')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function send() {
    let parsed
    try {
      parsed = JSON.parse(payload || '{}')
    } catch {
      setError('The payload is not valid JSON.')
      return
    }
    setBusy(true)
    setError('')
    try {
      await api.post('/events/send', { event: event.trim(), email: email.trim(), payload: parsed })
      onSent()
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not send.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={onClose} title="Send test event">
      <div className="space-y-4">
        <p className="text-sm text-muted">
          Works exactly like <span className="font-mono">POST /v1/events/send</span>: enabled automations with this
          trigger start, and runs waiting for it resume.
        </p>
        <Field label="Event">
          <Input list="send-event-names" value={event} onChange={(e) => setEvent(e.target.value)} placeholder="user.created" className="font-mono" />
          <datalist id="send-event-names">
            {events.map((e) => (
              <option key={e.id} value={e.name} />
            ))}
          </datalist>
        </Field>
        <Field label="Contact email" hint="A new address becomes a contact, as with the API.">
          <Input value={email} onChange={(e) => setEmail(e.target.value)} />
        </Field>
        <Field label="Payload">
          <textarea
            value={payload}
            onChange={(e) => setPayload(e.target.value)}
            spellCheck={false}
            className="h-28 w-full resize-y rounded-lg border border-border bg-bg p-3 font-mono text-xs text-text focus:outline-none focus:ring-2 focus:ring-accent/40"
          />
        </Field>
        {error && <p className="text-sm text-danger">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={send} disabled={busy || !event.trim()}>
            <Send className="h-4 w-4" /> Send
          </Button>
        </div>
      </div>
    </Modal>
  )
}
