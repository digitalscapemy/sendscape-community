import { useEffect, useState } from 'react'
import { RefreshCw, X } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Field, Input, Modal } from '../ui'
import { formatDate } from '../../lib/dates'

// Users > Email domains: the automatic throwaway-provider lists (ours + the
// community list refreshed daily), a "check a domain" box and the allow list
// for providers that are on a list by mistake. Bans and every listed provider
// are browsable in the table below; bump reloadKey when the table changes the
// allow list so the counts here follow.
export default function ThrowawayProviders({ onChanged, reloadKey = 0 }) {
  const [status, setStatus] = useState(null)
  const [error, setError] = useState('')
  const [updating, setUpdating] = useState(false)
  const [notice, setNotice] = useState('')
  const [allowing, setAllowing] = useState(null)

  useEffect(() => {
    api.get('/superadmin/disposable-domains')
      .then((r) => setStatus(r.data.data))
      .catch(() => setError('Could not load the throwaway provider list.'))
  }, [reloadKey])

  async function update() {
    setError('')
    setNotice('')
    setUpdating(true)
    try {
      const r = await api.post('/superadmin/disposable-domains/refresh')
      setStatus(r.data.data)
      setNotice(`Updated: ${r.data.data.community.toLocaleString()} domains from the community list.`)
      onChanged?.()
    } catch (err) {
      setError(err.response?.data?.message || 'Update failed; the current list was kept.')
    } finally {
      setUpdating(false)
    }
  }

  async function removeAllow(domain) {
    setError('')
    try {
      const r = await api.delete(`/superadmin/disposable-domains/allow/${encodeURIComponent(domain)}`)
      setStatus(r.data.data)
      onChanged?.()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not remove the exception.')
    }
  }

  return (
    <Card className="mb-6 p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 className="text-sm font-semibold text-text">Throwaway email providers</h2>
          <p className="mt-0.5 text-sm text-muted">Refused automatically at signup. The community list updates itself every day.</p>
          {status && (
            <p className="mt-2 text-xs text-muted">
              <span className="font-medium text-text">{status.total.toLocaleString()} domains</span>
              {' · '}
              {status.community.toLocaleString()} community, {status.own.toLocaleString()} ours
              {' · '}
              {status.updated_at ? `updated ${formatDate(status.updated_at)}` : 'bundled copy (not downloaded yet)'}
            </p>
          )}
        </div>
        <Button size="sm" variant="secondary" onClick={update} disabled={updating}>
          <RefreshCw className={`h-3.5 w-3.5 ${updating ? 'animate-spin' : ''}`} />
          {updating ? 'Updating...' : 'Update now'}
        </Button>
      </div>

      {error && <div className="mt-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      {notice && <div className="mt-3 rounded-lg bg-success-soft px-3 py-2 text-sm text-success">{notice}</div>}

      <CheckDomain onAllow={setAllowing} />

      {status?.allowed.length > 0 && (
        <div className="mt-4 border-t border-border pt-4">
          <div className="mb-2 text-xs font-medium text-muted">Allowed despite the list</div>
          <ul className="flex flex-wrap gap-2">
            {status.allowed.map((a) => (
              <li key={a.domain} className="flex items-center gap-1.5 rounded-lg border border-border px-2.5 py-1" title={a.reason || undefined}>
                <span className="font-mono text-xs text-text">{a.domain}</span>
                {a.reason && <span className="hidden max-w-[16rem] truncate text-xs text-muted sm:inline">· {a.reason}</span>}
                <button
                  type="button"
                  onClick={() => removeAllow(a.domain)}
                  className="rounded p-0.5 text-muted hover:bg-surface-2 hover:text-text"
                  aria-label={`Remove the exception for ${a.domain}`}
                >
                  <X className="h-3.5 w-3.5" />
                </button>
              </li>
            ))}
          </ul>
        </div>
      )}

      <AllowModal
        domain={allowing}
        onClose={() => setAllowing(null)}
        onAllowed={(next) => {
          setAllowing(null)
          setStatus(next)
          onChanged?.()
        }}
      />
    </Card>
  )
}

function CheckDomain({ onAllow }) {
  const [value, setValue] = useState('')
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function check(e) {
    e.preventDefault()
    setError('')
    setResult(null)
    setBusy(true)
    try {
      const r = await api.get('/superadmin/disposable-domains/check', { params: { domain: value.trim() } })
      setResult(r.data.data)
    } catch (err) {
      setError(err.response?.data?.errors?.domain?.[0] || err.response?.data?.message || 'Could not check that domain.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="mt-4">
      <form onSubmit={check} className="flex flex-wrap items-center gap-2">
        <Input
          value={value}
          onChange={(e) => { setValue(e.target.value); setResult(null) }}
          placeholder="Check a domain, e.g. yopmail.com"
          className="w-full max-w-sm"
        />
        <Button type="submit" size="sm" variant="ghost" disabled={busy || !value.trim()}>
          {busy ? 'Checking...' : 'Check'}
        </Button>
      </form>
      {error && <p className="mt-2 text-sm text-danger">{error}</p>}
      {result && <CheckResult result={result} onAllow={onAllow} />}
    </div>
  )
}

function CheckResult({ result, onAllow }) {
  const d = <span className="font-mono">{result.domain}</span>

  if (result.banned) {
    return (
      <p className="mt-2 text-sm text-danger">
        {d} is blocked: you banned {result.banned.domain} in the table below
        {result.banned.reason ? ` (${result.banned.reason})` : ''}.
      </p>
    )
  }

  if (result.disposable) {
    return (
      <div className="mt-2 flex flex-wrap items-center gap-2 text-sm">
        <span className="text-danger">
          {d} is blocked: it is on {result.disposable === 'own' ? 'our own throwaway list' : 'the community throwaway list'}.
        </span>
        <Button size="sm" variant="ghost" onClick={() => onAllow(result.domain)}>
          Allow this domain
        </Button>
      </div>
    )
  }

  return (
    <p className="mt-2 text-sm text-success">
      {d} can sign up{result.allowed ? ` - you allowed ${result.allowed} as an exception` : ''}.
    </p>
  )
}

export function AllowModal({ domain, onClose, onAllowed }) {
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    setReason('')
    setError('')
  }, [domain])

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const r = await api.post('/superadmin/disposable-domains/allow', { domain, reason: reason || null })
      onAllowed(r.data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not allow the domain.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!domain} onClose={onClose} title={`Allow ${domain}?`}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-muted">
          Addresses at this domain and its subdomains can sign up again, even though it is on a throwaway list. The exception stays when the list updates. Your own bans still apply.
        </p>
        <Field label="Reason">
          <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="e.g. real customer's company domain" />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy}>
            {busy ? 'Allowing...' : 'Allow domain'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
