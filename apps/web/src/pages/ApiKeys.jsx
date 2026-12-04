import { useEffect, useState } from 'react'
import { KeyRound, Plus, Trash2 } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, EmptyState, Field, Input, Modal, PageHeader, Select } from '../components/ui'
import StatusPill from '../components/StatusPill'
import { formatDate, formatDateTimeShort } from '../lib/dates'
import SkeletonGroup, { SkeletonPageHeader, SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import CopyableMono from '../components/CopyableMono'
import CodeBlock from '../components/CodeBlock'
import { apiSnippets, n8nSnippets } from '../lib/snippets'

export default function ApiKeys() {
  const [keys, setKeys] = useState(null)
  const [domains, setDomains] = useState([])
  const [open, setOpen] = useState(false)
  const [name, setName] = useState('')
  const [expiresIn, setExpiresIn] = useState('')
  const [permission, setPermission] = useState('full_access')
  const [domainId, setDomainId] = useState('')
  const [secret, setSecret] = useState(null)
  const [lastKey, setLastKey] = useState(null)
  const [busy, setBusy] = useState(false)
  const [loadError, setLoadError] = useState(null)
  const [revoking, setRevoking] = useState(null)
  const [snippet, setSnippet] = useState('api')
  const gate = useSkeletonGate(!!keys)

  function load() {
    setLoadError(null)
    api
      .get('/api-keys')
      .then((r) => setKeys(r.data.data))
      .catch(setLoadError)
    api.get('/domains').then((r) => setDomains(r.data.data))
  }
  useEffect(load, [])

  async function create(e) {
    e.preventDefault()
    setBusy(true)
    try {
      const { data } = await api.post('/api-keys', {
        name,
        permission,
        domain_id: domainId ? Number(domainId) : null,
        expires_in_days: expiresIn ? Number(expiresIn) : null,
      })
      setSecret(data.plaintext)
      setLastKey(data.plaintext) // keep for the quickstart snippet this session
      setName('')
      setExpiresIn('')
      setPermission('full_access')
      setDomainId('')
      setOpen(false)
      load()
    } finally {
      setBusy(false)
    }
  }

  if (loadError && !keys) return <LoadError error={loadError} onRetry={load} />

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action description={false} />
        <SkeletonTable cols={5} rows={3} />
      </SkeletonGroup>
    )
  }

  const verifiedDomain = domains.find((d) => d.verification_status === 'verified')?.domain

  return (
    <div>
      <PageHeader
        title="API Keys"
        action={
          <Button onClick={() => setOpen(true)}>
            <Plus className="h-4 w-4" /> Create key
          </Button>
        }
      />

      {keys.length === 0 ? (
        <EmptyState
          icon={KeyRound}
          title="No API keys"
          description="Create a key to send email via the HTTP API."
          action={<Button onClick={() => setOpen(true)}>Create key</Button>}
        />
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Name</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Token</th>
                  <th className="px-5 py-2.5 font-medium">Permission</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Domain</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Last used</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Expires</th>
                  <th className="hidden px-5 py-2.5 font-medium 2xl:table-cell">Created</th>
                  <th className="w-12 px-5 py-2.5" />
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {keys.map((k) => (
                  <tr key={k.id}>
                    <td className="min-w-[10rem] px-5 py-3">
                      <div className="flex flex-wrap items-center gap-2 font-medium text-text">
                        {k.name}
                        {k.expired && <StatusPill status="failed" label="Expired" />}
                      </div>
                      {/* Columns hidden on phones fold into a second line. */}
                      <div className="mt-0.5 text-xs text-muted sm:hidden">
                        <span className="font-mono">{k.prefix}••••</span> · <LastUsed at={k.last_used_at} />
                      </div>
                    </td>
                    <td className="hidden whitespace-nowrap px-5 py-3 font-mono text-xs text-muted sm:table-cell">
                      {k.prefix}••••
                    </td>
                    <td className="whitespace-nowrap px-5 py-3">
                      <StatusPill
                        status={k.permission}
                        label={k.permission === 'sending_access' ? 'Sending only' : 'Full access'}
                      />
                    </td>
                    <td className="hidden whitespace-nowrap px-5 py-3 md:table-cell">
                      {k.domain ? (
                        <span className="font-mono text-xs text-text">{k.domain}</span>
                      ) : (
                        <span className="text-xs text-muted">All domains</span>
                      )}
                    </td>
                    <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted md:table-cell">
                      <LastUsed at={k.last_used_at} />
                    </td>
                    <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted lg:table-cell">
                      {k.expires_at ? formatDate(k.expires_at) : 'Never'}
                    </td>
                    <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted 2xl:table-cell">
                      {k.created_at ? formatDate(k.created_at) : '-'}
                    </td>
                    <td className="px-5 py-3 text-right">
                      <button
                        onClick={() => setRevoking(k)}
                        title="Revoke key"
                        aria-label={`Revoke ${k.name}`}
                        className="rounded-md p-1.5 text-muted hover:bg-danger-soft hover:text-danger"
                      >
                        <Trash2 className="h-4 w-4" />
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      <div className="mt-8">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 className="text-sm font-semibold text-text">Quickstart</h2>
          <div className="flex gap-1.5">
            {SNIPPET_TABS.map((t) => (
              <button
                key={t.key}
                type="button"
                aria-pressed={snippet === t.key}
                onClick={() => setSnippet(t.key)}
                className={`h-8 rounded-full px-3.5 text-xs transition-colors ${
                  snippet === t.key ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2'
                }`}
              >
                {t.label}
              </button>
            ))}
          </div>
        </div>
        <p className="mb-3 mt-1 text-sm text-muted">
          {snippet === 'n8n'
            ? 'Use the HTTP Request node (API key) or the built-in Send Email node (SMTP). No custom node required.'
            : verifiedDomain
              ? `Using your verified domain ${verifiedDomain}. Replace the recipient and send.`
              : 'Verify a domain first, then send from any address on it.'}
          {!lastKey && ' Replace YOUR_API_KEY with a key from above.'}
        </p>
        <CodeBlock
          key={snippet}
          tabs={(snippet === 'n8n' ? n8nSnippets : apiSnippets)({
            apiKey: lastKey || 'YOUR_API_KEY',
            fromDomain: verifiedDomain || 'yourdomain.com',
          })}
        />
      </div>

      <Modal open={open} onClose={() => setOpen(false)} title="Create API key">
        <form onSubmit={create} className="space-y-4">
          <Field label="Name">
            <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="Production" autoFocus />
          </Field>
          <Field
            label="Permission"
            hint="Sending-only keys can call POST /v1/emails but cannot read your email log. Use them in apps that just send."
          >
            <Select value={permission} onChange={(e) => setPermission(e.target.value)}>
              <option value="full_access">Full access</option>
              <option value="sending_access">Sending only</option>
            </Select>
          </Field>
          <Field label="Domain" hint="Restrict the key to one sending domain (and its subdomains).">
            <Select value={domainId} onChange={(e) => setDomainId(e.target.value)}>
              <option value="">All domains</option>
              {domains.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.domain}
                </option>
              ))}
            </Select>
          </Field>
          <Field
            label="Expires"
            hint="A key with no expiry works until you revoke it. Rotating on a schedule limits the damage of a leak."
          >
            <Select value={expiresIn} onChange={(e) => setExpiresIn(e.target.value)}>
              <option value="">Never</option>
              <option value="30">In 30 days</option>
              <option value="90">In 90 days</option>
              <option value="365">In a year</option>
            </Select>
          </Field>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy}>
              {busy ? 'Creating…' : 'Create'}
            </Button>
          </div>
        </form>
      </Modal>

      <RevealOnce
        open={!!secret}
        onClose={() => setSecret(null)}
        title="Copy your API key"
        note="This is the only time you'll see this key. Store it somewhere safe."
        value={secret}
      />

      <RevokeKeyModal
        apiKey={revoking}
        onClose={() => setRevoking(null)}
        onRevoked={() => {
          setRevoking(null)
          load()
        }}
      />
    </div>
  )
}

const SNIPPET_TABS = [
  { key: 'api', label: 'HTTP API' },
  { key: 'n8n', label: 'n8n' },
]

// "Never used" is the operationally useful state - it is how you find the
// key you minted, pasted somewhere and forgot.
function LastUsed({ at }) {
  return at ? formatDateTimeShort(at) : 'Never used'
}

function RevokeKeyModal({ apiKey, onClose, onRevoked }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  function close() {
    setError('')
    onClose()
  }

  async function revoke() {
    setError('')
    setBusy(true)
    try {
      await api.delete(`/api-keys/${apiKey.id}`)
      onRevoked()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not revoke the key.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!apiKey} onClose={close} title={`Revoke ${apiKey?.name}?`}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <p className="mb-4 text-sm text-muted">Apps using this key stop working immediately. This cannot be undone.</p>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={close}>
          Cancel
        </Button>
        <Button variant="danger" disabled={busy} onClick={revoke}>
          {busy ? 'Revoking...' : 'Revoke key'}
        </Button>
      </div>
    </Modal>
  )
}

export function RevealOnce({ open, onClose, title, note, value }) {
  return (
    <Modal open={open} onClose={onClose} title={title}>
      <p className="mb-3 text-sm text-muted">{note}</p>
      {value && <CopyableMono value={value} className="w-full" />}
      <div className="mt-4 flex justify-end">
        <Button onClick={onClose}>Done</Button>
      </div>
    </Modal>
  )
}
