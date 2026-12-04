import { useEffect, useState } from 'react'
import { Plus, Server, Trash2 } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, EmptyState, Field, Input, Modal, PageHeader } from '../components/ui'
import { formatDate, formatDateTimeShort } from '../lib/dates'
import SkeletonGroup, { SkeletonFormCard, SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import CopyableMono from '../components/CopyableMono'
import CodeBlock from '../components/CodeBlock'
import { smtpSnippets } from '../lib/snippets'
import { RevealOnce } from './ApiKeys'

export default function SmtpCredentials() {
  const [creds, setCreds] = useState(null)
  const [meta, setMeta] = useState({ host: '', ports: [] })
  const [open, setOpen] = useState(false)
  const [label, setLabel] = useState('')
  const [secret, setSecret] = useState(null)
  const [busy, setBusy] = useState(false)
  const gate = useSkeletonGate(!!creds)

  function load() {
    api.get('/smtp-credentials').then((r) => {
      setCreds(r.data.data)
      setMeta({ host: r.data.host, ports: r.data.ports })
    })
  }
  useEffect(load, [])

  async function create(e) {
    e.preventDefault()
    setBusy(true)
    try {
      const { data } = await api.post('/smtp-credentials', { label })
      setSecret({ username: data.data.username, password: data.password })
      setLabel('')
      setOpen(false)
      load()
    } finally {
      setBusy(false)
    }
  }

  async function remove(id) {
    if (!confirm('Delete these SMTP credentials?')) return
    await api.delete(`/smtp-credentials/${id}`)
    load()
  }

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action description={false} />
        <div className="space-y-4">
          <SkeletonFormCard fields={2} />
          <SkeletonList rows={2} />
        </div>
      </SkeletonGroup>
    )
  }

  return (
    <div>
      <PageHeader
        title="SMTP Credentials"
        action={
          <Button onClick={() => setOpen(true)}>
            <Plus className="h-4 w-4" /> New credentials
          </Button>
        }
      />

      <Card className="mb-4 p-5">
        <h3 className="mb-3 text-sm font-medium text-text">Connection settings</h3>
        <div className="grid gap-3 sm:grid-cols-2">
          <Detail label="Host">
            <CopyableMono value={meta.host} />
          </Detail>
          <Detail label="Ports (STARTTLS / TLS)">
            <div className="flex gap-2">
              {meta.ports.map((p) => (
                <CopyableMono key={p} value={String(p)} />
              ))}
            </div>
          </Detail>
        </div>
      </Card>

      {creds.length === 0 ? (
        <EmptyState
          icon={Server}
          title="No SMTP credentials"
          description="Generate a username and password, then set them in your app's mail settings."
          action={<Button onClick={() => setOpen(true)}>New credentials</Button>}
        />
      ) : (
        <Card>
          <ul className="divide-y divide-border">
            {creds.map((c) => (
              <li key={c.id} className="flex items-center justify-between gap-4 px-5 py-4">
                <div className="min-w-0">
                  <div className="text-sm font-medium text-text">{c.label || 'SMTP credential'}</div>
                  <div className="mt-0.5 font-mono text-xs text-muted">{c.username}</div>
                  {/* Already returned by the API and already maintained on every
                      relay auth - it just was not shown. */}
                  <div className="mt-0.5 text-xs text-muted">
                    {c.last_used_at
                      ? `Last used ${formatDateTimeShort(c.last_used_at)}`
                      : 'Never used'}
                    {c.created_at ? ` · Created ${formatDate(c.created_at)}` : ''}
                  </div>
                </div>
                <button
                  onClick={() => remove(c.id)}
                  className="shrink-0 text-muted hover:text-danger"
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </li>
            ))}
          </ul>
        </Card>
      )}

      <div className="mt-6">
        <h2 className="text-sm font-semibold text-text">Use in your app</h2>
        <p className="mb-3 mt-1 text-sm text-muted">
          Drop these into any app that sends over SMTP - no code changes. The password is the
          one shown when you create a credential.
        </p>
        <CodeBlock
          tabs={smtpSnippets({
            username: creds[0]?.username || 'YOUR_SMTP_USERNAME',
            host: meta.host,
          })}
        />
      </div>

      <Modal open={open} onClose={() => setOpen(false)} title="New SMTP credentials">
        <form onSubmit={create} className="space-y-4">
          <Field label="Label" hint="Optional - e.g. WordPress, Laravel app">
            <Input value={label} onChange={(e) => setLabel(e.target.value)} autoFocus />
          </Field>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy}>
              {busy ? 'Generating…' : 'Generate'}
            </Button>
          </div>
        </form>
      </Modal>

      <Modal open={!!secret} onClose={() => setSecret(null)} title="Your SMTP credentials">
        <p className="mb-3 text-sm text-muted">
          This password is shown only once. Save it in your app's mail settings now.
        </p>
        {secret && (
          <div className="space-y-2">
            <Detail label="Username">
              <CopyableMono value={secret.username} className="w-full" />
            </Detail>
            <Detail label="Password">
              <CopyableMono value={secret.password} className="w-full" />
            </Detail>
          </div>
        )}
        <div className="mt-4 flex justify-end">
          <Button onClick={() => setSecret(null)}>Done</Button>
        </div>
      </Modal>
    </div>
  )
}

function Detail({ label, children }) {
  return (
    <div>
      <div className="mb-1 text-xs text-muted">{label}</div>
      {children}
    </div>
  )
}
