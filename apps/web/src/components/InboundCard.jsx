import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Inbox, Plus, RefreshCw, TriangleAlert, X } from 'lucide-react'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { clearDomainsCache } from '../lib/useDomains'
import { Button, Card, Input, Modal, Spinner } from './ui'
import Toggle from './Toggle'
import StatusPill from './StatusPill'
import RecordSection from './RecordSection'

const STATUS_PILL = { off: 'disabled', pending: 'pending', verified: 'verified' }
const STATUS_LABEL = { off: 'Off', pending: 'Waiting for MX', verified: 'Receiving' }

// Receiving for ONE domain. Everything here is this domain's own setting:
// on/off, accepted addresses, which webhook endpoints hear about it. The MX
// goes on the root domain, so turning it on replaces the domain's current
// mailbox provider - the confirm dialog says so before anything changes.
export default function InboundCard({ domain, onChange, canWrite, canReadWebhooks, account }) {
  const inbound = domain.inbound
  const [busy, setBusy] = useState(false)
  const [checking, setChecking] = useState(false)
  const [error, setError] = useState('')
  const [confirm, setConfirm] = useState(null) // 'enable' | 'disable'
  const [mode, setMode] = useState(inbound.mode)
  const [addresses, setAddresses] = useState(inbound.addresses)
  const [draft, setDraft] = useState('')
  const [endpointIds, setEndpointIds] = useState(inbound.endpoint_ids)
  const [endpoints, setEndpoints] = useState(null)
  const [stats, setStats] = useState(null)
  const [saved, setSaved] = useState(false)
  const poll = useRef(null)

  // Re-sync local edits when the domain (and so the server's view) changes.
  const serverSettings = `${inbound.mode}|${inbound.addresses.join(',')}|${JSON.stringify(inbound.endpoint_ids)}`
  useEffect(() => {
    setMode(inbound.mode)
    setAddresses(inbound.addresses)
    setEndpointIds(inbound.endpoint_ids)
  }, [domain.id, serverSettings])

  useEffect(() => {
    if (!inbound.enabled) return
    api.get(`/domains/${domain.id}/inbound/stats`).then((r) => setStats(r.data.data)).catch(() => {})
  }, [domain.id, inbound.enabled])

  useEffect(() => {
    if (!inbound.enabled || !canReadWebhooks || endpoints) return
    api.get('/webhooks').then((r) => setEndpoints(r.data.data)).catch(() => setEndpoints([]))
  }, [inbound.enabled, canReadWebhooks])

  // Waiting on the customer's DNS: re-check every 15s like the sending records.
  useEffect(() => {
    if (inbound.enabled && inbound.status !== 'verified') {
      poll.current = setInterval(() => check(true), 15000)
      return () => clearInterval(poll.current)
    }
  }, [inbound.enabled, inbound.status])

  async function patch(body) {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.patch(`/domains/${domain.id}/inbound`, body)
      clearDomainsCache()
      onChange(data.data)
      return true
    } catch (err) {
      const errors = err.response?.data?.errors
      setError(
        (errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not update receiving.'
      )
      return false
    } finally {
      setBusy(false)
    }
  }

  async function check(quiet = false) {
    if (!quiet) setChecking(true)
    try {
      const { data } = await api.post(`/domains/${domain.id}/inbound/check`)
      onChange(data.data)
    } catch {
      // the next poll or click tries again
    } finally {
      if (!quiet) setChecking(false)
    }
  }

  async function toggle(enabled) {
    if (await patch({ enabled })) setConfirm(null)
  }

  function addDraft() {
    const value = draft.trim().toLowerCase().replace(new RegExp(`@${domain.domain}$`), '')
    if (!value) return
    if (!addresses.includes(value)) setAddresses([...addresses, value])
    setDraft('')
  }

  async function saveSettings() {
    setSaved(false)
    const ok = await patch({ mode, addresses, endpoint_ids: endpointIds })
    if (ok) setSaved(true)
  }

  const dirty =
    mode !== inbound.mode ||
    addresses.join(',') !== inbound.addresses.join(',') ||
    JSON.stringify(endpointIds) !== JSON.stringify(inbound.endpoint_ids)
  const receivingEndpoints = (endpoints || []).filter((e) => e.events.includes('email.received'))
  const foreignMx = inbound.foreign_mx || []

  return (
    <Card className="mt-6 p-5">
      <div className="flex items-start justify-between gap-4">
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-sm font-semibold text-text">Receiving</h3>
            <StatusPill status={STATUS_PILL[inbound.status]} label={STATUS_LABEL[inbound.status]} />
          </div>
          <p className="mt-1 text-sm text-muted">
            Receive email sent to addresses <span className="font-mono">@{domain.domain}</span>. Each message shows on
            the Received page, fires the <span className="font-mono text-xs">email.received</span> webhook and counts
            toward your monthly quota, the same as a sent email.
          </p>
        </div>
        <Toggle
          checked={inbound.enabled}
          disabled={!canWrite || busy || domain.verification_status !== 'verified'}
          onChange={(v) => setConfirm(v ? 'enable' : 'disable')}
        />
      </div>

      {domain.verification_status !== 'verified' && !inbound.enabled && (
        <p className="mt-3 text-sm text-muted">Verify the domain first, then you can turn receiving on.</p>
      )}

      {inbound.enabled && (
        <div className="mt-5 space-y-5">
          {foreignMx.length > 0 && (
            <div className="flex gap-3 rounded-lg bg-danger-soft px-4 py-3 text-sm text-text">
              <TriangleAlert className="mt-0.5 h-4 w-4 shrink-0 text-danger" />
              <div className="min-w-0">
                <p className="font-medium">Other MX records are still on {domain.domain}</p>
                <p className="mt-1 text-muted">
                  Remove <span className="break-all font-mono text-xs">{foreignMx.join(', ')}</span> and add the MX
                  record below. While both exist, some mail goes to your old provider and some comes here.
                </p>
              </div>
            </div>
          )}

          <div>
            <RecordSection
              title="Receiving records"
              status={inbound.status === 'verified' ? 'verified' : 'pending'}
              records={inbound.records}
            />
            {inbound.status !== 'verified' && (
              <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                <span className="flex items-center gap-2 text-xs text-muted">
                  <Spinner className="h-3.5 w-3.5" /> Waiting for the MX record. We check every 15 seconds.
                </span>
                <Button size="sm" variant="outline" onClick={() => check()} disabled={checking}>
                  <RefreshCw className={`h-4 w-4 ${checking ? 'animate-spin' : ''}`} /> Check now
                </Button>
              </div>
            )}
          </div>

          {stats && (
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <Stat label="Received · 7 days" value={stats.last_7_days.received} />
              <Stat label="Received · 30 days" value={stats.last_30_days.received} />
              <Stat label="Flagged as spam · 30 days" value={stats.last_30_days.spam} />
              <Stat label="Dropped · 30 days" value={stats.last_30_days.dropped} />
            </div>
          )}

          <div>
            <h4 className="text-xs font-semibold uppercase tracking-wide text-muted">Accepted addresses</h4>
            <div className="mt-2 space-y-2">
              {[
                ['catch_all', 'Every address', `Anything @${domain.domain}`],
                ['addresses', 'Only these addresses', 'Mail to any other address is dropped'],
              ].map(([value, label, hint]) => (
                <label key={value} className="flex cursor-pointer items-start gap-2.5">
                  <input
                    type="radio"
                    name={`inbound-mode-${domain.id}`}
                    className="mt-1 accent-accent"
                    checked={mode === value}
                    disabled={!canWrite}
                    onChange={() => setMode(value)}
                  />
                  <span className="text-sm text-text">
                    {label} <span className="text-muted">- {hint}</span>
                  </span>
                </label>
              ))}
            </div>

            {mode === 'addresses' && (
              <div className="mt-3">
                <div className="flex flex-wrap gap-2">
                  {addresses.map((a) => (
                    <span
                      key={a}
                      className="inline-flex items-center gap-1 rounded-full bg-surface-2 px-2.5 py-1 font-mono text-xs text-text"
                    >
                      {a}@{domain.domain}
                      {canWrite && (
                        <button
                          type="button"
                          aria-label={`Remove ${a}`}
                          className="text-muted hover:text-text"
                          onClick={() => setAddresses(addresses.filter((x) => x !== a))}
                        >
                          <X className="h-3 w-3" />
                        </button>
                      )}
                    </span>
                  ))}
                </div>
                {canWrite && (
                  <div className="mt-2 flex max-w-md gap-2">
                    <Input
                      value={draft}
                      onChange={(e) => setDraft(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                          e.preventDefault()
                          addDraft()
                        }
                      }}
                      placeholder="support, billing, *+orders"
                    />
                    <Button variant="outline" onClick={addDraft} disabled={!draft.trim()}>
                      <Plus className="h-4 w-4" /> Add
                    </Button>
                  </div>
                )}
                <p className="mt-2 text-xs text-muted">
                  Use * as a wildcard: <span className="font-mono">*+orders</span> accepts shop+orders, team+orders
                  and so on.
                </p>
              </div>
            )}
          </div>

          {canReadWebhooks && (
            <div>
              <h4 className="text-xs font-semibold uppercase tracking-wide text-muted">Webhook endpoints</h4>
              {endpoints === null ? (
                <Spinner className="mt-2 h-4 w-4" />
              ) : receivingEndpoints.length === 0 ? (
                <p className="mt-2 text-sm text-muted">
                  No endpoint listens for <span className="font-mono text-xs">email.received</span> yet.{' '}
                  <Link to={dash(account, '/webhooks')} className="text-accent hover:underline">
                    Add one on Webhooks
                  </Link>
                  .
                </p>
              ) : (
                <div className="mt-2 space-y-2">
                  <label className="flex cursor-pointer items-center gap-2.5 text-sm text-text">
                    <input
                      type="checkbox"
                      className="accent-accent"
                      checked={endpointIds === null}
                      disabled={!canWrite}
                      onChange={(e) => setEndpointIds(e.target.checked ? null : [])}
                    />
                    All endpoints subscribed to email.received
                  </label>
                  {endpointIds !== null &&
                    receivingEndpoints.map((e) => (
                      <label key={e.id} className="flex cursor-pointer items-center gap-2.5 pl-6 text-sm text-text">
                        <input
                          type="checkbox"
                          className="accent-accent"
                          checked={endpointIds.includes(e.id)}
                          disabled={!canWrite}
                          onChange={(ev) =>
                            setEndpointIds(
                              ev.target.checked ? [...endpointIds, e.id] : endpointIds.filter((x) => x !== e.id)
                            )
                          }
                        />
                        <span className="min-w-0 truncate font-mono text-xs">{e.url}</span>
                      </label>
                    ))}
                </div>
              )}
            </div>
          )}

          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4">
            <Link
              to={dash(account, `/received?domain=${encodeURIComponent(domain.domain)}`)}
              className="inline-flex items-center gap-1.5 text-sm text-accent hover:underline"
            >
              <Inbox className="h-4 w-4" /> View received emails
            </Link>
            {canWrite && (
              <div className="flex items-center gap-3">
                {saved && !dirty && <span className="text-xs text-success">Saved</span>}
                <Button size="sm" onClick={saveSettings} disabled={!dirty || busy}>
                  {busy ? 'Saving…' : 'Save'}
                </Button>
              </div>
            )}
          </div>
        </div>
      )}

      {error && <p className="mt-3 text-sm text-danger">{error}</p>}

      <Modal
        open={confirm === 'enable'}
        onClose={() => !busy && setConfirm(null)}
        title={`Receive email on ${domain.domain}?`}
      >
        <p className="text-sm text-muted">
          You'll add an MX record on <span className="font-mono text-text">{domain.domain}</span> itself. MX records
          decide where a domain's mail goes, so once it is in place, mail for every address on this domain comes to
          Sendscape instead of your current mailbox provider (Google Workspace, Microsoft 365, Zoho...).
        </p>
        <p className="mt-3 text-sm text-muted">
          If people already use mailboxes on this domain, use a domain without mailboxes for receiving instead.
        </p>
        {error && <p className="mt-3 text-sm text-danger">{error}</p>}
        <div className="mt-5 flex justify-end gap-2">
          <Button variant="outline" onClick={() => setConfirm(null)} disabled={busy}>
            Cancel
          </Button>
          <Button onClick={() => toggle(true)} disabled={busy}>
            {busy ? 'Turning on…' : 'Turn on receiving'}
          </Button>
        </div>
      </Modal>

      <Modal open={confirm === 'disable'} onClose={() => !busy && setConfirm(null)} title="Stop receiving?">
        <p className="text-sm text-muted">
          New mail to <span className="font-mono text-text">@{domain.domain}</span> will be dropped. Email you already
          received stays on the Received page. Remember to point the MX record back to your mailbox provider if you
          use one.
        </p>
        {error && <p className="mt-3 text-sm text-danger">{error}</p>}
        <div className="mt-5 flex justify-end gap-2">
          <Button variant="outline" onClick={() => setConfirm(null)} disabled={busy}>
            Cancel
          </Button>
          <Button variant="danger" onClick={() => toggle(false)} disabled={busy}>
            {busy ? 'Stopping…' : 'Stop receiving'}
          </Button>
        </div>
      </Modal>
    </Card>
  )
}

function Stat({ label, value }) {
  return (
    <div className="rounded-lg border border-border px-3 py-2.5">
      <div className="text-xs text-muted">{label}</div>
      <div className="mt-0.5 text-lg font-semibold tabular-nums text-text">{value}</div>
    </div>
  )
}
