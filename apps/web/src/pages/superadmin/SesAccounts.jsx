import { useEffect, useState } from 'react'
import { AlertCircle, Plus, RefreshCw } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Field, Input, Modal, PageHeader, Select } from '../../components/ui'
import SkeletonGroup, { SkeletonFormCard } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import LoadError from '../../components/LoadError'
import { Flag } from '../../components/RegionSelect'
import { formatDateTime } from '../../lib/dates'

// The AWS accounts we send through, and how each stands with AWS in every
// region (asked live with GetAccount). Adding an account here does not move
// any mail to it yet.
export default function SuperadminSesAccounts() {
  const [accounts, setAccounts] = useState(null)
  const [regions, setRegions] = useState([])
  const [loadError, setLoadError] = useState(null)
  const [editing, setEditing] = useState(null) // null | 'new' | account
  const gate = useSkeletonGate(!!accounts)

  function load() {
    setLoadError(null)
    api.get('/superadmin/ses-accounts').then((r) => setAccounts(r.data.data)).catch(setLoadError)
    api.get('/superadmin/regions').then((r) => setRegions(r.data.data)).catch(() => {})
  }
  useEffect(load, [])

  const replace = (a) => setAccounts((list) => list.map((x) => (x.id === a.id ? a : x)))

  return (
    <div>
      <PageHeader
        title="SES accounts"
        description="The AWS accounts we send through. Check asks AWS how each one stands, region by region."
        action={
          <Button size="sm" onClick={() => setEditing('new')}>
            <Plus className="h-4 w-4" /> Add account
          </Button>
        }
      />

      {loadError && !accounts ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonFormCard />
          </SkeletonGroup>
        )
      ) : (
        <div className="space-y-4">
          {accounts.map((a) => (
            <AccountCard key={a.id} account={a} regions={regions} onChange={replace} onEdit={() => setEditing(a)} />
          ))}
          <p className="text-xs text-muted">
            New accounts need production access requested in the AWS console first, per region. Domains still all send
            from the main account; moving domains between accounts comes next.
          </p>
        </div>
      )}

      <AccountModal
        account={editing}
        onClose={() => setEditing(null)}
        onSaved={(a, created) => {
          setAccounts((list) => (created ? [...list, a] : list.map((x) => (x.id === a.id ? a : x))))
          setEditing(null)
        }}
        onDeleted={(list) => {
          setAccounts(list)
          setEditing(null)
        }}
      />
    </div>
  )
}

const STATUS_TONE = {
  HEALTHY: 'bg-success-soft text-success',
  PROBATION: 'bg-warning-soft text-warning',
  SHUTDOWN: 'bg-danger-soft text-danger',
}

function AccountCard({ account: a, regions, onChange, onEdit }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const label = (id) => regions.find((r) => r.id === id)

  async function check() {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post(`/superadmin/ses-accounts/${a.id}/check`)
      onChange(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not reach AWS. Please try again.')
    }
    setBusy(false)
  }

  const rows = Object.entries(a.last_check || {})

  return (
    <Card className="p-5">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="text-sm font-semibold text-text">{a.name}</h2>
        {a.aws_account_id && <span className="font-mono text-xs text-muted">{a.aws_account_id}</span>}
        {a.is_default && <span className="rounded-md bg-accent-soft px-1.5 py-0.5 text-[11px] font-medium text-accent">Main</span>}
        <span className="rounded-md bg-surface-2 px-1.5 py-0.5 text-[11px] font-medium capitalize text-muted">{a.purpose}</span>
        <span className="text-xs text-muted">
          {a.uses_env_credentials ? 'Keys from the server env' : a.access_key_hint ? `Key ${a.access_key_hint}` : 'No keys'}
        </span>
        <div className="ml-auto flex gap-2">
          <Button size="sm" variant="secondary" onClick={onEdit}>
            Edit
          </Button>
          <Button size="sm" variant="secondary" disabled={busy} onClick={check}>
            <RefreshCw className={`h-4 w-4 ${busy ? 'animate-spin' : ''}`} /> {busy ? 'Checking…' : 'Check'}
          </Button>
        </div>
      </div>
      {a.notes && <p className="mt-2 text-sm text-muted">{a.notes}</p>}

      {rows.length === 0 ? (
        <p className="mt-4 text-sm text-muted">Not checked yet. Press Check to ask AWS.</p>
      ) : (
        <div className="mt-4 overflow-x-auto">
          <table className="w-full min-w-[560px] text-sm">
            <thead>
              <tr className="text-left text-xs text-muted">
                <th className="py-1.5 pr-3 font-medium">Region</th>
                <th className="py-1.5 pr-3 font-medium">Status</th>
                <th className="py-1.5 pr-3 font-medium">Access</th>
                <th className="py-1.5 pr-3 font-medium">Rate</th>
                <th className="py-1.5 font-medium">Sent / 24h quota</th>
              </tr>
            </thead>
            <tbody>
              {rows.map(([id, s]) => {
                const r = label(id)
                return (
                  <tr key={id} className="border-t border-border">
                    <td className="py-2 pr-3">
                      <span className="flex items-center gap-1.5">
                        {r?.flag && <Flag code={r.flag} />}
                        <span className="text-text">{r?.label || id}</span>
                        <span className="font-mono text-xs text-muted">{id}</span>
                      </span>
                    </td>
                    {s.ok ? (
                      <>
                        <td className="py-2 pr-3">
                          <span className={`rounded-md px-1.5 py-0.5 text-[11px] font-medium ${STATUS_TONE[s.enforcement] || 'bg-surface-2 text-muted'}`}>
                            {s.enforcement || 'Unknown'}
                          </span>
                          {!s.sending_enabled && <span className="ml-1.5 text-xs text-danger">sending off</span>}
                        </td>
                        <td className="py-2 pr-3 text-muted">{s.production ? 'Production' : 'Sandbox'}</td>
                        <td className="py-2 pr-3 text-muted">{s.max_send_rate ? `${s.max_send_rate.toLocaleString()}/s` : '-'}</td>
                        <td className="py-2 text-muted">
                          {s.sent_24h !== null && s.max_24h_send ? `${s.sent_24h.toLocaleString()} / ${s.max_24h_send.toLocaleString()}` : '-'}
                        </td>
                      </>
                    ) : (
                      <td colSpan={4} className="py-2 text-danger">
                        {s.error}: {s.message}
                      </td>
                    )}
                  </tr>
                )
              })}
            </tbody>
          </table>
          {a.last_checked_at && <p className="mt-2 text-xs text-muted">Checked {formatDateTime(a.last_checked_at)}</p>}
        </div>
      )}

      {error && (
        <p className="mt-3 flex items-center gap-1.5 text-sm text-danger">
          <AlertCircle className="h-4 w-4 shrink-0" /> {error}
        </p>
      )}
    </Card>
  )
}

const EMPTY = { name: '', aws_account_id: '', purpose: 'main', access_key_id: '', secret_access_key: '', notes: '' }

function AccountModal({ account, onClose, onSaved, onDeleted }) {
  const creating = account === 'new'
  const [form, setForm] = useState(EMPTY)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    setError('')
    if (!account) return
    setForm(
      creating
        ? EMPTY
        : { ...EMPTY, name: account.name, aws_account_id: account.aws_account_id || '', purpose: account.purpose, notes: account.notes || '' },
    )
  }, [account, creating])

  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value })

  async function save() {
    setBusy(true)
    setError('')
    const payload = { ...form, aws_account_id: form.aws_account_id || null, notes: form.notes || null }
    if (!creating && account.uses_env_credentials) {
      delete payload.access_key_id
      delete payload.secret_access_key
    }
    try {
      const { data } = creating
        ? await api.post('/superadmin/ses-accounts', payload)
        : await api.patch(`/superadmin/ses-accounts/${account.id}`, payload)
      onSaved(data.data, creating)
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not save. Please try again.')
    }
    setBusy(false)
  }

  async function remove() {
    if (!window.confirm(`Remove ${account.name}? Its keys are deleted from Sendscape.`)) return
    setBusy(true)
    try {
      const { data } = await api.delete(`/superadmin/ses-accounts/${account.id}`)
      onDeleted(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not remove it.')
    }
    setBusy(false)
  }

  const envKeys = !creating && account?.uses_env_credentials

  return (
    <Modal open={!!account} onClose={onClose} title={creating ? 'Add SES account' : `Edit ${account?.name ?? ''}`}>
      <div className="space-y-4">
        <Field label="Name">
          <Input value={form.name} onChange={set('name')} placeholder="e.g. Probation" />
        </Field>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="AWS account ID" hint="12 digits.">
            <Input value={form.aws_account_id} onChange={set('aws_account_id')} placeholder="123456789012" inputMode="numeric" />
          </Field>
          <Field label="Purpose">
            <Select value={form.purpose} onChange={set('purpose')}>
              <option value="main">Main (trusted senders)</option>
              <option value="probation">Probation (new senders)</option>
            </Select>
          </Field>
        </div>
        {envKeys ? (
          <p className="text-sm text-muted">This account uses the keys from the server env (SES_KEY / SES_SECRET).</p>
        ) : (
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Access key ID" hint={creating ? 'An IAM user with the same SES policy as the main account.' : 'Blank = keep the stored key.'}>
              <Input value={form.access_key_id} onChange={set('access_key_id')} placeholder={creating ? 'AKIA…' : account?.access_key_hint || ''} autoComplete="off" />
            </Field>
            <Field label="Secret access key" hint={creating ? 'Stored encrypted, never shown again.' : 'Blank = keep the stored secret.'}>
              <Input type="password" value={form.secret_access_key} onChange={set('secret_access_key')} autoComplete="new-password" />
            </Field>
          </div>
        )}
        <Field label="Notes">
          <Input value={form.notes} onChange={set('notes')} placeholder="Optional" />
        </Field>

        {error && (
          <p className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}

        <div className="flex flex-wrap items-center gap-2">
          <Button disabled={busy || !form.name} onClick={save}>
            {busy ? 'Saving…' : creating ? 'Add and check' : 'Save'}
          </Button>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          {!creating && account && !account.is_default && (
            <Button variant="danger" className="ml-auto" disabled={busy} onClick={remove}>
              Remove
            </Button>
          )}
        </div>
      </div>
    </Modal>
  )
}
