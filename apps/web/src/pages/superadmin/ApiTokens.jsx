import { useEffect, useState } from 'react'
import { AlertCircle, KeyRound, Plus } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, EmptyState, Field, Input, Modal, PageHeader, Select } from '../../components/ui'
import LoadError from '../../components/LoadError'
import { RevealOnce } from '../ApiKeys'
import { formatDateTime } from '../../lib/dates'

// Read-only operator tokens (sa_...) for the local admin MCP / CLI. A token
// can only call GET /api/superadmin/*, never change anything, and never
// manage tokens. Shown once at creation.
export default function SuperadminApiTokens() {
  const [rows, setRows] = useState(null)
  const [lifetimes, setLifetimes] = useState([7, 30, 90])
  const [loadError, setLoadError] = useState(null)
  const [creating, setCreating] = useState(false)
  const [revealed, setRevealed] = useState(null)

  function load() {
    setLoadError(null)
    api
      .get('/superadmin/api-tokens')
      .then((r) => {
        setRows(r.data.data)
        if (r.data.lifetimes) setLifetimes(r.data.lifetimes)
      })
      .catch(setLoadError)
  }
  useEffect(load, [])

  async function revoke(t) {
    if (!window.confirm(`Revoke "${t.name}"? Anything using it stops working at once.`)) return
    await api.delete(`/superadmin/api-tokens/${t.id}`)
    load()
  }

  const status = (t) => (t.revoked_at ? 'Revoked' : new Date(t.expires_at) < new Date() ? 'Expired' : 'Active')

  return (
    <div>
      <PageHeader
        title="API tokens"
        description="Read-only tokens for the local admin MCP. They can look at everything in this panel and change nothing."
        action={
          <Button size="sm" onClick={() => setCreating(true)}>
            <Plus className="h-4 w-4" /> New token
          </Button>
        }
      />

      {loadError && !rows ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !rows ? null : rows.length === 0 ? (
        <EmptyState icon={KeyRound} title="No tokens yet" description="Create one to use the admin MCP from your own computer." />
      ) : (
        <Card className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="text-left text-xs text-muted">
              <tr>
                <th className="px-4 py-2 font-medium">Name</th>
                <th className="px-4 py-2 font-medium">Token</th>
                <th className="px-4 py-2 font-medium">Owner</th>
                <th className="px-4 py-2 font-medium">Expires</th>
                <th className="px-4 py-2 font-medium">Last used</th>
                <th className="px-4 py-2 font-medium">Status</th>
                <th className="px-4 py-2" />
              </tr>
            </thead>
            <tbody>
              {rows.map((t) => (
                <tr key={t.id} className="border-t border-border">
                  <td className="px-4 py-2 text-text">{t.name}</td>
                  <td className="px-4 py-2 font-mono text-xs text-muted">{t.prefix}…</td>
                  <td className="px-4 py-2 text-muted">{t.owner}</td>
                  <td className="px-4 py-2 text-muted">{formatDateTime(t.expires_at)}</td>
                  <td className="px-4 py-2 text-muted">
                    {t.last_used_at ? `${formatDateTime(t.last_used_at)}${t.last_used_ip ? ` · ${t.last_used_ip}` : ''}` : 'Never'}
                  </td>
                  <td className="px-4 py-2 text-muted">{status(t)}</td>
                  <td className="px-4 py-2 text-right">
                    {!t.revoked_at && (
                      <Button size="sm" variant="ghost" onClick={() => revoke(t)}>
                        Revoke
                      </Button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </Card>
      )}

      <CreateToken
        open={creating}
        lifetimes={lifetimes}
        onClose={() => setCreating(false)}
        onCreated={(token) => {
          setCreating(false)
          setRevealed(token)
          load()
        }}
      />
      <RevealOnce
        open={!!revealed}
        onClose={() => setRevealed(null)}
        title="Copy your token"
        note="This is the only time it is shown. Put it in SENDSCAPE_ADMIN_TOKEN for the admin MCP. Anyone holding it can read every account in this panel."
        value={revealed}
      />
    </div>
  )
}

function CreateToken({ open, lifetimes, onClose, onCreated }) {
  const [name, setName] = useState('')
  const [days, setDays] = useState('30')
  const [ips, setIps] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function submit(e) {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const allowed = ips
        .split(/[\s,]+/)
        .map((s) => s.trim())
        .filter(Boolean)
      const { data } = await api.post('/superadmin/api-tokens', { name, days: Number(days), allowed_ips: allowed })
      setName('')
      setIps('')
      onCreated(data.token)
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not create the token.')
    }
    setBusy(false)
  }

  return (
    <Modal open={open} onClose={onClose} title="New read-only token">
      <form onSubmit={submit} className="space-y-4">
        <Field label="Name" hint="Where it is used, e.g. “laptop - Claude Code”.">
          <Input required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} />
        </Field>
        <Field label="Expires after">
          <Select value={days} onChange={(e) => setDays(e.target.value)}>
            {lifetimes.map((d) => (
              <option key={d} value={String(d)}>
                {d} days
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Allowed IPs (optional)" hint="Comma-separated IPs or CIDR ranges. Blank = any IP.">
          <Input placeholder="e.g. 203.0.113.7" value={ips} onChange={(e) => setIps(e.target.value)} />
        </Field>
        {error && (
          <p className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy || !name.trim()}>
            {busy ? 'Creating…' : 'Create token'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
