import { useEffect, useMemo, useRef, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { dash } from '../lib/paths'
import { useAuth } from '../auth/AuthContext'
import { useEditor, EditorContent } from '@tiptap/react'
import StarterKit from '@tiptap/starter-kit'
import Link from '@tiptap/extension-link'
import {
  AlertCircle,
  CalendarClock,
  Check,
  CheckCircle2,
  ChevronDown,
  Eye,
  FlaskConical,
  Megaphone,
  Send,
} from 'lucide-react'
import api from '../lib/api'
import { Button, Card, Field, Input, Modal, PageHeader } from '../components/ui'
import useDomains from '../lib/useDomains'
import useDismiss from '../lib/useDismiss'
import { PreviewModal, TestSendModal } from '../components/BroadcastModals'
import { InsertTagMenu, Toolbar } from '../components/EmailEditorKit'
import { toDateTimeLocal } from '../lib/dates'
import GroupPills from '../components/GroupPills'

const EMPTY_FORM = {
  from_name: '',
  from_local: 'news',
  domain_name: '',
  reply_to: '',
  subject: '',
  editor_mode: 'rich',
  audience_type: 'all',
  group_ids: [],
  segment_id: null,
}

/**
 * Compose screen for new broadcasts AND draft editing (BroadcastDetail
 * renders this while the broadcast is still a draft).
 */
export default function BroadcastCompose({ broadcast = null, onChanged = null }) {
  const { user, account } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const domains = useDomains()
  const verifiedDomains = useMemo(
    () => domains.filter((d) => d.verification_status === 'verified' && d.sending_enabled !== false),
    [domains],
  )

  const [form, setForm] = useState(EMPTY_FORM)
  const [htmlContent, setHtmlContent] = useState('') // html-mode textarea content
  const [groups, setGroups] = useState([])
  const [segments, setSegments] = useState([])
  const [propertyKeys, setPropertyKeys] = useState([])
  const textareaRef = useRef(null)
  // Set when confirmSend created the draft but the send step then failed
  // (quota, validation): a retry must reuse it, not POST another draft.
  const createdIdRef = useRef(null)
  const [audienceCount, setAudienceCount] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [savedAt, setSavedAt] = useState(null)
  const [confirmOpen, setConfirmOpen] = useState(false)
  const [when, setWhen] = useState('now') // now | later
  const [scheduledAt, setScheduledAt] = useState('')
  // The PERSON's zone - the same one dates.js renders with, so what the
  // picker shows is what the rest of the dashboard shows.
  const timezone = user?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone
  // 'preview' | 'test' | null - which modal is open (they need a saved id).
  const [modal, setModal] = useState(null)
  const hydrated = useRef(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  const editor = useEditor({
    extensions: [StarterKit, Link.configure({ openOnClick: false })],
    content: '',
    editorProps: { attributes: { class: 'broadcast-editor-content' } },
  })

  useEffect(() => {
    api.get('/contact-groups').then((r) => setGroups(r.data.data))
    api.get('/segments').then((r) => setSegments(r.data.data))
    api.get('/contacts/property-keys').then((r) => setPropertyKeys(r.data.data))
  }, [])

  // Hydrate from an existing draft exactly once (editor may mount late).
  useEffect(() => {
    if (!broadcast || !editor || hydrated.current) return
    hydrated.current = true
    const [local, domainName] = (broadcast.from_address || '@').split('@')
    setForm({
      from_name: broadcast.from_name || '',
      from_local: local || 'news',
      domain_name: domainName || '',
      reply_to: broadcast.reply_to || '',
      subject: broadcast.subject || '',
      editor_mode: broadcast.editor_mode || 'rich',
      audience_type: broadcast.audience_type || 'all',
      group_ids: broadcast.group_ids || [],
      segment_id: broadcast.segment_id ?? null,
    })
    if ((broadcast.editor_mode || 'rich') === 'rich') {
      editor.commands.setContent(broadcast.html || '')
    } else {
      setHtmlContent(broadcast.html || '')
    }
  }, [broadcast, editor])

  // A brand-new broadcast has no id to preview, so the first Preview/Test
  // saves it and lands here via navigate(..., { state: { open } }) - reopen
  // the modal the author asked for, once.
  useEffect(() => {
    const wanted = location.state?.open
    if (broadcast && wanted && (wanted === 'preview' || wanted === 'test')) {
      setModal(wanted)
      navigate(location.pathname, { replace: true, state: null })
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [broadcast?.id])

  // Default the domain select once domains load (new broadcasts).
  useEffect(() => {
    if (!form.domain_name && verifiedDomains.length > 0 && !broadcast) {
      setForm((f) => ({ ...f, domain_name: verifiedDomains[0].domain }))
    }
  }, [verifiedDomains, form.domain_name, broadcast])

  // Live audience count.
  useEffect(() => {
    const params = { audience_type: form.audience_type }
    if (form.audience_type === 'groups') params.group_ids = form.group_ids
    if (form.audience_type === 'segment' && form.segment_id) params.segment_id = form.segment_id
    const t = setTimeout(
      () => api.get('/broadcasts/audience-count', { params }).then((r) => setAudienceCount(r.data.data.count)),
      200,
    )
    return () => clearTimeout(t)
  }, [form.audience_type, form.group_ids, form.segment_id])

  function currentHtml() {
    return form.editor_mode === 'rich' ? (editor?.getHTML() ?? '') : htmlContent
  }

  // Insert a {{tag}} where the author is: the editor's cursor, or the HTML
  // textarea's caret (falling back to the end when it has never had focus).
  function insertTag(tag) {
    if (form.editor_mode === 'rich') {
      editor?.chain().focus().insertContent(tag).run()
      return
    }
    const el = textareaRef.current
    const start = el?.selectionStart ?? htmlContent.length
    const end = el?.selectionEnd ?? htmlContent.length
    setHtmlContent(htmlContent.slice(0, start) + tag + htmlContent.slice(end))
    requestAnimationFrame(() => {
      if (!el) return
      el.focus()
      el.setSelectionRange(start + tag.length, start + tag.length)
    })
  }

  function switchMode(mode) {
    if (mode === form.editor_mode) return
    if (mode === 'html') {
      setHtmlContent(editor?.getHTML() ?? '')
    } else {
      editor?.commands.setContent(htmlContent || '')
    }
    setForm((f) => ({ ...f, editor_mode: mode }))
  }

  function payload() {
    return {
      from_name: form.from_name || null,
      from_address: form.domain_name ? `${form.from_local}@${form.domain_name}` : null,
      reply_to: form.reply_to || null,
      subject: form.subject || null,
      html: currentHtml(),
      editor_mode: form.editor_mode,
      audience_type: form.audience_type,
      group_ids: form.group_ids,
      segment_id: form.audience_type === 'segment' ? form.segment_id : null,
    }
  }

  async function saveDraft() {
    setBusy(true)
    setError('')
    try {
      if (broadcast) {
        const { data } = await api.patch(`/broadcasts/${broadcast.id}`, payload())
        setSavedAt(new Date())
        onChanged?.(data.data)
      } else {
        const { data } = await api.post('/broadcasts', payload())
        navigate(dash(account, `/broadcasts/${data.data.id}`), { replace: true })
      }
    } catch (err) {
      setError(firstError(err, 'Could not save the draft.'))
    } finally {
      setBusy(false)
    }
  }

  // Preview and test render server-side from the SAVED draft, so save first.
  async function openWithSave(which) {
    setBusy(true)
    setError('')
    try {
      if (broadcast) {
        const { data } = await api.patch(`/broadcasts/${broadcast.id}`, payload())
        setSavedAt(new Date())
        onChanged?.(data.data)
        setModal(which)
      } else {
        const { data } = await api.post('/broadcasts', payload())
        navigate(dash(account, `/broadcasts/${data.data.id}`), { replace: true, state: { open: which } })
      }
    } catch (err) {
      setError(firstError(err, 'Could not save the draft.'))
    } finally {
      setBusy(false)
    }
  }

  function openConfirm() {
    setWhen('now')
    setScheduledAt(toDateTimeLocal(new Date(Date.now() + 60 * 60 * 1000), timezone))
    setConfirmOpen(true)
  }

  async function confirmSend() {
    setBusy(true)
    setError('')
    try {
      let id = broadcast?.id ?? createdIdRef.current
      if (id) {
        await api.patch(`/broadcasts/${id}`, payload())
      } else {
        const { data } = await api.post('/broadcasts', payload())
        id = data.data.id
        createdIdRef.current = id
      }
      // The wall-clock value goes up verbatim with its zone; the server
      // converts once and stores an instant.
      await api.post(`/broadcasts/${id}/send`, when === 'later' ? { scheduled_at: scheduledAt, timezone } : {})
      navigate(dash(account, `/broadcasts/${id}`), { replace: true })
      onChanged?.()
    } catch (err) {
      setConfirmOpen(false)
      setError(firstError(err, when === 'later' ? 'Could not schedule the broadcast.' : 'Could not send the broadcast.'))
    } finally {
      setBusy(false)
    }
  }

  const scheduleMin = toDateTimeLocal(new Date(Date.now() + 5 * 60 * 1000), timezone)
  const scheduleMax = toDateTimeLocal(new Date(Date.now() + 30 * 24 * 60 * 60 * 1000), timezone)

  const sendReady = form.domain_name && form.subject && (audienceCount ?? 0) > 0

  return (
    <div>
      <PageHeader
        title={broadcast ? 'Edit broadcast' : 'New broadcast'}
        action={
          <div className="flex items-center gap-2">
            {savedAt && (
              <span className="flex items-center gap-1 text-xs text-success">
                <CheckCircle2 className="h-3.5 w-3.5" /> Saved
              </span>
            )}
            <Button variant="outline" onClick={saveDraft} disabled={busy}>
              Save draft
            </Button>
            <Button variant="outline" onClick={() => openWithSave('preview')} disabled={busy} title="See it as one contact will">
              <Eye className="h-4 w-4" /> Preview
            </Button>
            <Button variant="outline" onClick={() => openWithSave('test')} disabled={busy || !form.domain_name || !form.subject} title="Email it to yourself">
              <FlaskConical className="h-4 w-4" /> Send test
            </Button>
            <Button onClick={openConfirm} disabled={busy || !sendReady}>
              <Send className="h-4 w-4" /> Send
            </Button>
          </div>
        }
      />

      {error && (
        <div className="mb-4 flex items-center gap-1.5 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
          <AlertCircle className="h-4 w-4 shrink-0" /> {error}
        </div>
      )}

      {verifiedDomains.length === 0 && (
        <Card className="mb-4 px-5 py-4 text-sm text-muted">
          You need a verified sending domain before you can send broadcasts.{' '}
          <button onClick={() => navigate(dash(account, '/domains'))} className="text-accent hover:underline">
            Verify a domain
          </button>
        </Card>
      )}

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="space-y-4 lg:col-span-2">
          <Card className="space-y-4 px-5 py-5">
            <div className="grid gap-3 sm:grid-cols-2">
              <Field label="From name">
                <Input value={form.from_name} onChange={set('from_name')} placeholder="Acme Store" />
              </Field>
              <Field label="From address">
                <div className="flex items-center gap-1.5">
                  <div className="w-24 shrink-0">
                    <Input value={form.from_local} onChange={set('from_local')} />
                  </div>
                  <span className="text-sm text-muted">@</span>
                  <ListSelect
                    options={verifiedDomains.map((d) => ({ value: d.domain, label: d.domain }))}
                    value={form.domain_name}
                    placeholder="No verified domain"
                    onChange={(domain) => setForm((f) => ({ ...f, domain_name: domain }))}
                  />
                </div>
              </Field>
            </div>
            <Field
              label="Subject"
              hint={
                <>
                  Personalise it: <code className="text-accent">{'{{first_name|there}}'}</code> becomes the
                  contact&apos;s first name, or &ldquo;there&rdquo; when it is blank.
                </>
              }
            >
              <Input value={form.subject} onChange={set('subject')} placeholder="Your August promo is here" />
            </Field>
            <Field label="Reply-to" hint="optional">
              <Input type="email" value={form.reply_to} onChange={set('reply_to')} placeholder="support@yourdomain.com" />
            </Field>
          </Card>

          <Card className="overflow-hidden">
            <div className="flex items-center justify-between border-b border-border px-4 py-2">
              <div className="flex gap-1.5">
                {['rich', 'html'].map((mode) => (
                  <button
                    key={mode}
                    onClick={() => switchMode(mode)}
                    className={`h-8 rounded-lg px-3 text-sm transition-colors ${
                      form.editor_mode === mode ? 'bg-accent-soft text-accent font-medium' : 'text-muted hover:bg-surface'
                    }`}
                  >
                    {mode === 'rich' ? 'Editor' : 'HTML'}
                  </button>
                ))}
              </div>
              <div className="flex items-center gap-1">
                {form.editor_mode === 'rich' && editor && <Toolbar editor={editor} />}
                <InsertTagMenu propertyKeys={propertyKeys} onInsert={insertTag} />
              </div>
            </div>

            {form.editor_mode === 'rich' ? (
              <div className="broadcast-editor px-5 py-4" onClick={() => editor?.chain().focus().run()}>
                <EditorContent editor={editor} />
              </div>
            ) : (
              <div className="px-5 py-4">
                <textarea
                  ref={textareaRef}
                  value={htmlContent}
                  onChange={(e) => setHtmlContent(e.target.value)}
                  spellCheck={false}
                  className="h-64 w-full resize-y rounded-lg border border-border bg-surface p-3 font-mono text-xs text-text focus:outline-none focus:ring-2 focus:ring-accent"
                  placeholder="<p>Paste your email HTML…</p>"
                />
                <p className="mt-2 text-xs text-muted">
                  Tip: place <code className="text-accent">{'{{unsubscribe_url}}'}</code> where you want the
                  unsubscribe link - otherwise we add a footer automatically. Merge tags like{' '}
                  <code className="text-accent">{'{{first_name|there}}'}</code> work here too.
                </p>
              </div>
            )}
          </Card>
        </div>

        <div>
          <Card className="space-y-4 px-5 py-5">
            <div>
              <div className="mb-2 text-sm font-medium text-text">Audience</div>
              <div className="flex flex-wrap gap-1.5">
                {[
                  { value: 'all', label: 'All contacts' },
                  { value: 'groups', label: 'Groups' },
                  { value: 'segment', label: 'Segment' },
                ].map((opt) => (
                  <button
                    key={opt.value}
                    onClick={() => setForm((f) => ({ ...f, audience_type: opt.value }))}
                    className={`h-8 whitespace-nowrap rounded-lg px-3 text-sm transition-colors ${
                      form.audience_type === opt.value
                        ? 'bg-accent-soft text-accent font-medium'
                        : 'text-muted hover:bg-surface'
                    }`}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>
            </div>

            {form.audience_type === 'groups' && (
              <GroupPills
                groups={groups}
                selected={form.group_ids}
                showCount
                emptyText="No groups yet - create them on the Contacts page."
                onToggle={(id) =>
                  setForm((f) => ({
                    ...f,
                    group_ids: f.group_ids.includes(id) ? f.group_ids.filter((x) => x !== id) : [...f.group_ids, id],
                  }))
                }
              />
            )}

            {form.audience_type === 'segment' &&
              (segments.length === 0 ? (
                <p className="text-xs text-muted">No segments yet - build them on the Contacts page.</p>
              ) : (
                <ListSelect
                  options={segments.map((s) => ({
                    value: s.id,
                    label: s.name,
                    sub: s.contacts_count === null ? 'needs attention' : `${s.contacts_count}`,
                  }))}
                  value={form.segment_id}
                  placeholder="Choose a segment"
                  onChange={(id) => setForm((f) => ({ ...f, segment_id: id }))}
                />
              ))}

            <div className="rounded-lg bg-surface-2 px-3 py-2.5 text-sm">
              <span className="text-muted">Will send to </span>
              <span className="font-medium text-text">
                {audienceCount === null ? '…' : `${audienceCount} contact${audienceCount === 1 ? '' : 's'}`}
              </span>
              <div className="mt-0.5 text-xs text-muted">Unsubscribed contacts are always excluded.</div>
            </div>
          </Card>
        </div>
      </div>

      <PreviewModal broadcastId={broadcast?.id} open={modal === 'preview'} onClose={() => setModal(null)} />
      <TestSendModal broadcastId={broadcast?.id} open={modal === 'test'} onClose={() => setModal(null)} />

      <Modal open={confirmOpen} onClose={() => setConfirmOpen(false)} title="Send this broadcast?">
        <div className="space-y-4 text-sm">
          <p className="text-muted">
            <span className="font-medium text-text">&ldquo;{form.subject || '(no subject)'}&rdquo;</span> will be
            sent to <span className="font-medium text-text">{audienceCount} contact{audienceCount === 1 ? '' : 's'}</span>{' '}
            from{' '}
            <span className="font-mono text-text">
              {form.from_local}@{form.domain_name}
            </span>
            .
          </p>

          <div className="flex gap-1.5">
            {[
              { value: 'now', label: 'Send now' },
              { value: 'later', label: 'Schedule for later' },
            ].map((opt) => (
              <button
                key={opt.value}
                type="button"
                onClick={() => setWhen(opt.value)}
                className={`h-8 rounded-lg px-3 text-sm transition-colors ${
                  when === opt.value ? 'bg-accent-soft text-accent font-medium' : 'text-muted hover:bg-surface'
                }`}
              >
                {opt.label}
              </button>
            ))}
          </div>

          {when === 'later' && (
            <Field
              label="Send at"
              hint={`Times are in ${timezone.replace(/_/g, ' ')}. Between 5 minutes and 30 days from now; the audience is re-counted when it fires.`}
            >
              <Input
                type="datetime-local"
                value={scheduledAt}
                min={scheduleMin}
                max={scheduleMax}
                onChange={(e) => setScheduledAt(e.target.value)}
              />
            </Field>
          )}

          <p className="text-xs text-muted">
            {when === 'later'
              ? 'You can cancel a scheduled broadcast any time before it fires.'
              : 'Sending starts immediately and cannot be undone.'}
          </p>

          <div className="flex justify-end gap-2">
            <Button variant="ghost" onClick={() => setConfirmOpen(false)}>
              Cancel
            </Button>
            <Button onClick={confirmSend} disabled={busy || (when === 'later' && !scheduledAt)}>
              {when === 'later' ? <CalendarClock className="h-4 w-4" /> : <Megaphone className="h-4 w-4" />}
              {busy ? (when === 'later' ? 'Scheduling…' : 'Sending…') : when === 'later' ? 'Schedule' : 'Send now'}
            </Button>
          </div>
        </div>
      </Modal>
    </div>
  )
}

// Form-height picker in the house dropdown style (FilterDropdown's menu at
// Input height) - the native <select> popup ignores the theme. Options are
// {value, label, sub?}; sub renders muted on the right (a count).
function ListSelect({ options, value, onChange, placeholder }) {
  const [open, setOpen] = useState(false)
  const ref = useDismiss(open, () => setOpen(false))
  const current = options.find((o) => o.value === value)

  return (
    <div ref={ref} className="relative min-w-0 flex-1">
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="listbox"
        aria-expanded={open}
        className="flex h-10 w-full items-center justify-between gap-2 rounded-lg border border-border bg-bg px-3 text-sm text-text transition-colors hover:border-accent/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/40"
      >
        <span className={`truncate ${current ? '' : 'text-muted'}`}>{current?.label || placeholder}</span>
        <ChevronDown className={`h-4 w-4 shrink-0 text-muted transition-transform ${open ? 'rotate-180' : ''}`} />
      </button>
      {open && options.length > 0 && (
        <div
          role="listbox"
          className="absolute left-0 right-0 z-20 mt-1 max-h-60 overflow-y-auto rounded-lg border border-border bg-surface p-1 shadow-xl"
        >
          {options.map((o) => (
            <button
              key={o.value}
              type="button"
              role="option"
              aria-selected={o.value === value}
              onClick={() => {
                onChange(o.value)
                setOpen(false)
              }}
              className={`flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2 text-left text-sm transition-colors hover:bg-surface-2 ${
                o.value === value ? 'text-accent' : 'text-text'
              }`}
            >
              <span className="truncate">{o.label}</span>
              <span className="flex shrink-0 items-center gap-2 text-xs text-muted">
                {o.sub}
                {o.value === value && <Check className="h-3.5 w-3.5 text-accent" />}
              </span>
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

function firstError(err, fallback) {
  const errors = err.response?.data?.errors
  return (errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || fallback
}
