import { useCallback, useEffect, useState } from 'react'
import { ArrowRightLeft, Plus, RefreshCw, Trash2 } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Checkbox, Field, Input, Modal, Spinner } from '../../components/ui'
import StatusPill from '../../components/StatusPill'
import CopyableMono from '../../components/CopyableMono'
import SlideOver from '../../components/SlideOver'
import Toggle from '../../components/Toggle'
import { overallDomainPill } from '../../lib/domainStatus'
import { formatDate } from '../../lib/dates'

// An operator managing one customer's sending domains. Same backend lifecycle
// as the customer's own Domains page (DomainManager), so adding one here hands
// back the exact DNS records the customer would see.
export default function UserDomainsCard({ user, onChanged }) {
  const [domains, setDomains] = useState(null)
  const [error, setError] = useState('')
  const [adding, setAdding] = useState(false)
  const [selected, setSelected] = useState(null)
  const [removing, setRemoving] = useState(null)
  const [transferring, setTransferring] = useState(null)

  const base = `/superadmin/users/${user.id}/domains`

  const load = useCallback(() => {
    api
      .get(base)
      .then((r) => setDomains(r.data.data))
      .catch(() => setError('Could not load domains.'))
  }, [base])

  useEffect(() => {
    load()
  }, [load])

  // One row replaced in place - keeps the slide-over and list in sync.
  function replace(domain) {
    setDomains((list) => list.map((d) => (d.id === domain.id ? domain : d)))
    setSelected((s) => (s && s.id === domain.id ? domain : s))
  }

  return (
    <Card>
      <div className="flex items-center justify-between gap-3 border-b border-border px-5 py-3">
        <h3 className="text-sm font-medium text-text">
          Domains{domains && <span className="ml-1.5 text-muted">{domains.length} / {user.domain_limit}</span>}
        </h3>
        <Button size="sm" variant="secondary" onClick={() => setAdding(true)}>
          <Plus className="h-4 w-4" /> Add domain
        </Button>
      </div>

      {error && <div className="mx-5 mt-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}

      {domains === null ? (
        <div className="flex justify-center py-6">
          <Spinner />
        </div>
      ) : domains.length === 0 ? (
        <p className="px-5 py-6 text-center text-sm text-muted">No domains added.</p>
      ) : (
        <ul className="divide-y divide-border">
          {domains.map((d) => (
            <li key={d.id} className="flex items-center justify-between gap-3 px-5 py-3 text-sm">
              <button
                onClick={() => setSelected(d)}
                className="min-w-0 truncate text-left font-mono text-xs text-text hover:text-accent"
              >
                {d.domain}
              </button>
              <div className="flex shrink-0 items-center gap-2">
                <StatusPill status={overallDomainPill(d)} />
                <button
                  onClick={() => setTransferring(d)}
                  title="Transfer domain"
                  aria-label={`Transfer ${d.domain}`}
                  className="rounded-md p-1.5 text-muted hover:bg-surface-2 hover:text-text"
                >
                  <ArrowRightLeft className="h-4 w-4" />
                </button>
                <button
                  onClick={() => setRemoving(d)}
                  title="Delete domain"
                  aria-label={`Delete ${d.domain}`}
                  className="rounded-md p-1.5 text-muted hover:bg-danger-soft hover:text-danger"
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </div>
            </li>
          ))}
        </ul>
      )}

      <AddDomainModal
        open={adding}
        user={user}
        base={base}
        onClose={() => setAdding(false)}
        onAdded={(domain) => {
          setAdding(false)
          setDomains((list) => [domain, ...(list || [])])
          setSelected(domain)
          onChanged?.()
        }}
      />

      <DomainSlideOver domain={selected} base={base} onClose={() => setSelected(null)} onUpdated={replace} />

      <RemoveDomainModal
        domain={removing}
        base={base}
        onClose={() => setRemoving(null)}
        onRemoved={(id) => {
          setRemoving(null)
          setDomains((list) => list.filter((d) => d.id !== id))
          setSelected((s) => (s && s.id === id ? null : s))
          onChanged?.()
        }}
      />

      <TransferDomainModal
        domain={transferring}
        base={base}
        onClose={() => setTransferring(null)}
        onTransferred={(id) => {
          setTransferring(null)
          setDomains((list) => list.filter((d) => d.id !== id))
          setSelected((s) => (s && s.id === id ? null : s))
          onChanged?.()
        }}
      />
    </Card>
  )
}

function TransferDomainModal({ domain, base, onClose, onTransferred }) {
  const [email, setEmail] = useState('')
  const [ignoreLimit, setIgnoreLimit] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  function close() {
    setEmail('')
    setIgnoreLimit(false)
    setError('')
    onClose()
  }

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.post(`${base}/${domain.id}/transfer`, { email: email.trim(), ignore_limit: ignoreLimit })
      setEmail('')
      setIgnoreLimit(false)
      onTransferred(domain.id)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not transfer the domain.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!domain} onClose={close} title={`Transfer ${domain?.domain}`}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-muted">
          The domain moves with its verification and DNS records, so the new owner can send right away. Send
          history stays with this account, and API keys bound to this domain stop working.
        </p>
        <Field label="New owner's email">
          <Input
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder="owner@example.com"
            autoComplete="off"
            required
          />
        </Field>
        <Checkbox
          checked={ignoreLimit}
          onChange={(e) => setIgnoreLimit(e.target.checked)}
          label="Allow beyond the new owner's domain limit"
        />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy || !email.trim()}>
            {busy ? 'Transferring...' : 'Transfer domain'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

function AddDomainModal({ open, user, base, onClose, onAdded }) {
  const [domain, setDomain] = useState('')
  const [ignoreLimit, setIgnoreLimit] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  function close() {
    setDomain('')
    setIgnoreLimit(false)
    setError('')
    onClose()
  }

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const r = await api.post(base, { domain: domain.trim(), ignore_limit: ignoreLimit })
      setDomain('')
      setIgnoreLimit(false)
      onAdded(r.data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not add the domain.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={close} title={`Add a domain for ${user.email}`}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <form onSubmit={submit} className="space-y-4">
        <Field label="Domain" hint="The customer still has to add the DNS records shown next.">
          <Input
            value={domain}
            onChange={(e) => setDomain(e.target.value)}
            placeholder="example.com"
            autoComplete="off"
            required
          />
        </Field>
        <Checkbox
          checked={ignoreLimit}
          onChange={(e) => setIgnoreLimit(e.target.checked)}
          label={`Allow beyond the plan's domain limit (${user.domain_limit})`}
        />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy || !domain.trim()}>
            {busy ? 'Adding...' : 'Add domain'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

function DomainSlideOver({ domain, base, onClose, onUpdated }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function run(request) {
    setError('')
    setBusy(true)
    try {
      const r = await request()
      onUpdated(r.data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Request failed.')
    } finally {
      setBusy(false)
    }
  }

  const verify = () => run(() => api.post(`${base}/${domain.id}/verify`))
  const track = (field, value) => run(() => api.patch(`${base}/${domain.id}`, { [field]: value }))

  return (
    <SlideOver open={!!domain} onClose={onClose} title={domain?.domain || ''}>
      {domain && (
        <div className="space-y-6">
          {error && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}

          <div className="space-y-2 text-sm">
            <Row label="Status">
              <StatusPill status={overallDomainPill(domain)} />
            </Row>
            <Row label="Sending">
              <StatusPill
                status={domain.sending_enabled ? 'enabled' : 'disabled'}
                label={domain.sending_enabled ? 'Enabled' : 'Disabled'}
              />
            </Row>
            {domain.verified_at && <Row label="Verified">{formatDate(domain.verified_at)}</Row>}
            {domain.last_checked_at && <Row label="Last checked">{formatDate(domain.last_checked_at)}</Row>}
          </div>

          <Button variant="secondary" disabled={busy} onClick={verify}>
            <RefreshCw className={`h-4 w-4 ${busy ? 'animate-spin' : ''}`} /> Check status now
          </Button>

          <div className="space-y-3">
            <h4 className="text-xs font-medium uppercase tracking-wide text-muted">Tracking</h4>
            <Row label="Open tracking">
              <Toggle checked={domain.track_opens} disabled={busy} onChange={(v) => track('track_opens', v)} />
            </Row>
            <Row label="Click tracking">
              <Toggle checked={domain.track_clicks} disabled={busy} onChange={(v) => track('track_clicks', v)} />
            </Row>
          </div>

          <div className="space-y-3">
            <h4 className="text-xs font-medium uppercase tracking-wide text-muted">DNS records</h4>
            {domain.dns_records.map((r, i) => (
              <div key={i} className="space-y-1.5 rounded-lg border border-border p-3">
                <div className="flex items-center gap-2 text-xs text-muted">
                  <span className="font-mono font-medium text-text">{r.type}</span>
                  {r.priority != null && <span>Priority {r.priority}</span>}
                </div>
                <div className="text-xs text-muted">Name</div>
                <CopyableMono value={r.name} />
                <div className="text-xs text-muted">Value</div>
                <CopyableMono value={r.value} />
              </div>
            ))}
          </div>
        </div>
      )}
    </SlideOver>
  )
}

function RemoveDomainModal({ domain, base, onClose, onRemoved }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function remove() {
    setError('')
    setBusy(true)
    try {
      await api.delete(`${base}/${domain.id}`)
      onRemoved(domain.id)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not delete the domain.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!domain} onClose={onClose} title={`Delete ${domain?.domain}?`}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <p className="mb-4 text-sm text-muted">
        The customer can no longer send from this domain. Their send history is kept.
      </p>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={onClose}>
          Cancel
        </Button>
        <Button variant="danger" disabled={busy} onClick={remove}>
          {busy ? 'Deleting...' : 'Delete domain'}
        </Button>
      </div>
    </Modal>
  )
}

function Row({ label, children }) {
  return (
    <div className="flex items-center justify-between gap-3">
      <span className="text-muted">{label}</span>
      {children}
    </div>
  )
}
