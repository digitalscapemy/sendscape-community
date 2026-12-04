import { useEffect, useRef, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ArrowLeft, Braces, Monitor, RotateCcw, Save, Send, Smartphone, TriangleAlert } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Field, Input, Modal } from '../../components/ui'
import LoadError from '../../components/LoadError'
import StatusPill from '../../components/StatusPill'
import Toggle from '../../components/Toggle'
import { Spinner } from '../../components/ui'

// One platform email: HTML + {{merge tags}} + [shortcodes] on the left, the
// real server render (sample values, branded shell) on the right. The preview
// renders UNSAVED edits, so the operator sees exactly what Save would send.
const SNIPPETS = [
  { label: 'Button', text: '[button url="{{dashboard_url}}"]Open dashboard[/button]' },
  { label: 'Callout', text: '[callout]Something worth noticing.[/callout]' },
  { label: 'Warning', text: '[callout tone="warning"]Something needs attention.[/callout]' },
  { label: 'Stats', text: '[stats]\n[row label="Label"]Value[/row]\n[/stats]' },
  { label: 'Eyebrow', text: '[eyebrow]Section[/eyebrow]' },
  { label: 'Small print', text: '[muted]Small print.[/muted]' },
  { label: 'Divider', text: '[divider]' },
  { label: 'If', text: '{{#if name}}Shown when name is set{{else}}Otherwise{{/if}}' },
]

export default function SuperadminEmailTemplateEditor() {
  const { key } = useParams()
  const [tpl, setTpl] = useState(null)
  const [failed, setFailed] = useState(null)
  const [form, setForm] = useState({ subject: '', preheader: '', html: '' })
  const [preview, setPreview] = useState(null)
  const [previewing, setPreviewing] = useState(false)
  const [device, setDevice] = useState('desktop')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [confirmReset, setConfirmReset] = useState(false)
  const [testOpen, setTestOpen] = useState(false)
  const htmlRef = useRef(null)

  function adopt(data) {
    setTpl(data)
    setForm({ subject: data.subject ?? '', preheader: data.preheader ?? '', html: data.html ?? '' })
  }

  function load() {
    setFailed(null)
    api.get(`/superadmin/email-templates/${key}`).then((r) => adopt(r.data.data)).catch((e) => setFailed(e))
  }
  useEffect(load, [key])

  // Debounced server render of the current (unsaved) form.
  useEffect(() => {
    if (!tpl) return
    setPreviewing(true)
    const t = setTimeout(() => {
      api
        .post(`/superadmin/email-templates/${key}/preview`, form)
        .then((r) => setPreview(r.data.data))
        .catch(() => {})
        .finally(() => setPreviewing(false))
    }, 450)
    return () => clearTimeout(t)
  }, [form, tpl, key])

  const dirty =
    tpl && (form.subject !== (tpl.subject ?? '') || form.preheader !== (tpl.preheader ?? '') || form.html !== (tpl.html ?? ''))

  // Warn before leaving with unsaved edits.
  useEffect(() => {
    if (!dirty) return
    const onUnload = (e) => {
      e.preventDefault()
      e.returnValue = ''
    }
    window.addEventListener('beforeunload', onUnload)
    return () => window.removeEventListener('beforeunload', onUnload)
  }, [dirty])

  function insert(text) {
    const el = htmlRef.current
    const start = el?.selectionStart ?? form.html.length
    const end = el?.selectionEnd ?? form.html.length
    const html = form.html.slice(0, start) + text + form.html.slice(end)
    setForm({ ...form, html })
    requestAnimationFrame(() => {
      if (!el) return
      el.focus()
      el.setSelectionRange(start + text.length, start + text.length)
    })
  }

  async function save() {
    setBusy(true)
    setError('')
    setNotice('')
    try {
      const r = await api.patch(`/superadmin/email-templates/${key}`, form)
      adopt(r.data.data)
      setNotice('Saved. It applies to every email from now on, including mail already queued.')
    } catch (err) {
      setError(err.response?.data?.message || 'Could not save the template.')
    } finally {
      setBusy(false)
    }
  }

  async function reset() {
    setConfirmReset(false)
    setBusy(true)
    setError('')
    setNotice('')
    try {
      const r = await api.delete(`/superadmin/email-templates/${key}`)
      adopt(r.data.data)
      setNotice('Restored the default template.')
    } catch (err) {
      setError(err.response?.data?.message || 'Could not reset the template.')
    } finally {
      setBusy(false)
    }
  }

  async function setEnabled(enabled) {
    setError('')
    try {
      const r = await api.patch(`/superadmin/email-templates/${key}`, { enabled })
      setTpl((t) => ({ ...t, enabled: r.data.data.enabled }))
    } catch (err) {
      setError(err.response?.data?.message || 'Could not update the template.')
    }
  }

  if (failed) return <LoadError error={failed} onRetry={load} backTo="/superadmin/email-templates" />
  if (!tpl) {
    return (
      <div className="flex justify-center py-20">
        <Spinner />
      </div>
    )
  }

  const isCustom = tpl.customized.subject || tpl.customized.preheader || tpl.customized.html
  const vars = tpl.variables.filter((v) => !v.global)
  const globals = tpl.variables.filter((v) => v.global)

  return (
    <div>
      <Link
        to="/superadmin/email-templates"
        className="mb-3 inline-flex items-center gap-1.5 text-sm text-muted hover:text-text"
      >
        <ArrowLeft className="h-4 w-4" /> Email templates
      </Link>

      <div className="mb-5 flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-xl font-semibold text-text">{tpl.label}</h1>
            {isCustom ? <StatusPill status="customized" /> : <StatusPill status="disabled" label="Default" />}
            {dirty && <StatusPill status="pending" label="Unsaved" />}
          </div>
          <p className="mt-1 text-sm text-muted">{tpl.description}</p>
          <p className="mt-1 font-mono text-xs text-muted/80">{tpl.key}</p>
        </div>
        <div className="flex shrink-0 flex-wrap items-center gap-2">
          {tpl.can_disable && (
            <label className="mr-2 flex items-center gap-2 text-sm text-muted">
              <Toggle checked={tpl.enabled} onChange={setEnabled} />
              {tpl.enabled ? 'Sending' : 'Switched off'}
            </label>
          )}
          <Button variant="ghost" onClick={() => setTestOpen(true)} disabled={busy}>
            <Send className="h-4 w-4" /> Send test
          </Button>
          <Button variant="outline" onClick={() => setConfirmReset(true)} disabled={busy || (!isCustom && !dirty)}>
            <RotateCcw className="h-4 w-4" /> Reset
          </Button>
          <Button onClick={save} disabled={busy || !dirty || !form.subject.trim()}>
            <Save className="h-4 w-4" /> {busy ? 'Saving…' : 'Save'}
          </Button>
        </div>
      </div>

      {error && <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      {notice && <div className="mb-4 rounded-lg bg-success-soft px-3 py-2 text-sm text-success">{notice}</div>}
      {!tpl.enabled && (
        <div className="mb-4 rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">
          This email is switched off - nobody receives it until you turn it back on.
        </div>
      )}

      <div className="grid gap-5 xl:grid-cols-2">
        {/* Editor */}
        <div className="min-w-0 space-y-4">
          <Card className="space-y-4 p-5">
            <Field label="Subject">
              <Input value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} maxLength={255} />
            </Field>
            <Field label="Preview text" hint="The grey line inbox lists show after the subject. Optional.">
              <Input
                value={form.preheader}
                onChange={(e) => setForm({ ...form, preheader: e.target.value })}
                maxLength={255}
              />
            </Field>
          </Card>

          <Card className="p-0">
            <div className="flex flex-wrap items-center gap-1.5 border-b border-border px-3 py-2">
              <span className="mr-1 text-xs font-medium text-muted">Insert</span>
              {SNIPPETS.map((s) => (
                <button
                  key={s.label}
                  type="button"
                  onClick={() => insert(s.text)}
                  className="rounded-md border border-border px-2 py-1 text-xs text-text hover:bg-surface-2"
                >
                  {s.label}
                </button>
              ))}
            </div>
            <textarea
              ref={htmlRef}
              value={form.html}
              onChange={(e) => setForm({ ...form, html: e.target.value })}
              spellCheck={false}
              rows={22}
              className="block w-full resize-y rounded-b-2xl border-0 bg-transparent px-4 py-3 font-mono text-xs leading-5 text-text focus:outline-none"
            />
          </Card>

          <Card className="p-4">
            <div className="mb-2 flex items-center gap-2 text-sm font-semibold text-text">
              <Braces className="h-4 w-4 text-accent" /> Variables
              <span className="font-normal text-muted">- click to insert</span>
            </div>
            <VarList vars={vars} onPick={(v) => insert(`{{${v}}}`)} />
            {globals.length > 0 && (
              <>
                <div className="mb-1.5 mt-3 text-xs font-medium text-muted">Available everywhere</div>
                <VarList vars={globals} onPick={(v) => insert(`{{${v}}}`)} />
              </>
            )}
            <p className="mt-3 text-xs text-muted">
              Values are escaped automatically. <code className="font-mono">{'{{name|fallback}}'}</code> prints the
              fallback when a value is empty. Plain <code className="font-mono">&lt;h1&gt;</code>,{' '}
              <code className="font-mono">&lt;p&gt;</code>, <code className="font-mono">&lt;ul&gt;</code> and links
              are styled for you.
            </p>
          </Card>
        </div>

        {/* Preview */}
        <div className="min-w-0 xl:sticky xl:top-4 xl:self-start">
          <Card className="overflow-hidden p-0">
            <div className="flex items-center justify-between gap-3 border-b border-border px-4 py-2.5">
              <div className="min-w-0">
                <div className="truncate text-sm font-medium text-text">{preview?.subject || form.subject}</div>
                {preview?.preheader && <div className="truncate text-xs text-muted">{preview.preheader}</div>}
              </div>
              <div className="flex shrink-0 items-center gap-2">
                {previewing && <Spinner className="h-4 w-4" />}
                <div className="flex rounded-lg border border-border p-0.5">
                  {[
                    ['desktop', Monitor],
                    ['mobile', Smartphone],
                  ].map(([d, Icon]) => (
                    <button
                      key={d}
                      type="button"
                      onClick={() => setDevice(d)}
                      aria-label={`${d} preview`}
                      className={`rounded-md p-1.5 ${device === d ? 'bg-surface-2 text-text' : 'text-muted hover:text-text'}`}
                    >
                      <Icon className="h-4 w-4" />
                    </button>
                  ))}
                </div>
              </div>
            </div>
            {preview?.unknown_tags?.length > 0 && (
              <div className="flex items-start gap-2 border-b border-border bg-warning-soft px-4 py-2 text-xs text-warning">
                <TriangleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                <span>
                  Unknown {preview.unknown_tags.length === 1 ? 'tag' : 'tags'}{' '}
                  {preview.unknown_tags.map((t) => `{{${t}}}`).join(', ')} - {preview.unknown_tags.length === 1 ? 'it' : 'they'} will
                  print nothing.
                </span>
              </div>
            )}
            <div className="flex justify-center bg-surface-2/60 p-3">
              <iframe
                title="Email preview"
                sandbox=""
                srcDoc={preview?.html ?? ''}
                className="h-[760px] max-w-full rounded-lg border border-border bg-white transition-all"
                style={{ width: device === 'mobile' ? 380 : '100%' }}
              />
            </div>
            <div className="border-t border-border px-4 py-2 text-[11px] text-muted">
              Rendered by the server with sample values. Real emails use the recipient’s data.
            </div>
          </Card>
        </div>
      </div>

      <Modal open={confirmReset} onClose={() => setConfirmReset(false)} title="Reset to the default template?">
        <p className="mb-5 text-sm text-muted">
          Your edits to the subject, preview text and body are discarded and the shipped default is used again.
          {tpl.can_disable && ' The on/off switch is kept.'}
        </p>
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={() => setConfirmReset(false)}>
            Cancel
          </Button>
          <Button onClick={reset}>
            <RotateCcw className="h-4 w-4" /> Reset
          </Button>
        </div>
      </Modal>

      <TestModal open={testOpen} onClose={() => setTestOpen(false)} templateKey={key} form={form} />
    </div>
  )
}

function VarList({ vars, onPick }) {
  return (
    <div className="flex flex-wrap gap-1.5">
      {vars.map((v) => (
        <button
          key={v.name}
          type="button"
          onClick={() => onPick(v.name)}
          title={`${v.description}${v.sample ? ` - e.g. ${v.sample.slice(0, 60)}` : ''}`}
          className="rounded-md bg-accent-soft px-2 py-1 font-mono text-[11px] text-accent hover:brightness-110"
        >
          {`{{${v.name}}}`}
        </button>
      ))}
    </div>
  )
}

function TestModal({ open, onClose, templateKey, form }) {
  const [to, setTo] = useState('')
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState(null)

  useEffect(() => {
    if (open) setResult(null)
  }, [open])

  async function send() {
    setBusy(true)
    setResult(null)
    try {
      const r = await api.post(`/superadmin/email-templates/${templateKey}/test`, { ...form, to: to.trim() || null })
      setResult({ ok: true, text: `Test sent to ${r.data.data.to}. It uses sample values and your unsaved edits.` })
    } catch (err) {
      setResult({
        ok: false,
        text:
          err.response?.status === 429
            ? 'Too many tests in a minute - wait a moment.'
            : err.response?.data?.message || 'Could not send the test.',
      })
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={busy ? undefined : onClose} title="Send a test email">
      <Field label="Send to" hint="Leave blank to send it to yourself. The subject is prefixed with [TEST].">
        <Input type="email" value={to} onChange={(e) => setTo(e.target.value)} placeholder="you@example.com" autoFocus />
      </Field>
      {result && (
        <div
          className={`mt-4 rounded-lg px-3 py-2 text-sm ${result.ok ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger'}`}
        >
          {result.text}
        </div>
      )}
      <div className="mt-5 flex justify-end gap-2">
        <Button variant="outline" onClick={onClose} disabled={busy}>
          Close
        </Button>
        <Button onClick={send} disabled={busy}>
          <Send className="h-4 w-4" /> {busy ? 'Sending…' : 'Send test'}
        </Button>
      </div>
    </Modal>
  )
}
