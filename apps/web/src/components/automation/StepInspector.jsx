import { useEffect, useMemo, useRef, useState } from 'react'
import { useEditor, EditorContent } from '@tiptap/react'
import StarterKit from '@tiptap/starter-kit'
import Link from '@tiptap/extension-link'
import { AlertCircle, Braces, Plus, Trash2, X } from 'lucide-react'
import { Button, Checkbox, Field, Input, Select } from '../ui'
import { InsertTagMenu, Toolbar } from '../EmailEditorKit'
import {
  BUILT_IN_EVENTS,
  DURATION_UNITS,
  NO_VALUE_OPS,
  OPERATORS,
  STEP_TYPES,
  formatDuration,
  parseDuration,
} from '../../lib/automation'
import { PUBLIC_API_URL } from '../../lib/snippets'

/**
 * The right-hand panel for one step. Every form is controlled: it calls
 * onChange(config) on each edit and the editor page owns the graph, so the
 * canvas summary updates as you type and Save sends exactly what is shown.
 *
 * ctx = { events: [{name, schema}], groups, domains, propertyKeys, waitEvents }
 */
export default function StepInspector({ step, onChange, onDelete, issue, ctx, readOnly = false }) {
  const def = STEP_TYPES[step.type]
  const Form = FORMS[step.type]
  const config = step.config || {}

  return (
    <div className="space-y-5">
      <div className="flex items-start gap-3">
        <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent">
          {def?.icon && <def.icon className="h-5 w-5" />}
        </div>
        <div className="min-w-0">
          <div className="text-sm font-semibold text-text">{def?.label}</div>
          <div className="truncate font-mono text-[11px] text-muted">{step.key}</div>
        </div>
      </div>

      {issue && (
        <div className="flex gap-2 rounded-lg bg-danger-soft px-3 py-2 text-xs text-danger">
          <AlertCircle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
          <span>{issue}</span>
        </div>
      )}

      <fieldset disabled={readOnly} className="space-y-4">
        {Form && <Form config={config} onChange={onChange} ctx={ctx} stepKey={step.key} />}
      </fieldset>

      {!readOnly && step.type !== 'trigger' && (
        <div className="border-t border-border pt-4">
          <Button variant="ghost" size="sm" className="text-danger hover:text-danger" onClick={onDelete}>
            <Trash2 className="h-4 w-4" /> Delete step
          </Button>
        </div>
      )}
    </div>
  )
}

// ------------------------------------------------------------- shared bits

function EventPicker({ value, onChange, events, allowBuiltIn = true, placeholder = 'user.created' }) {
  const id = useMemo(() => `ev-${Math.random().toString(36).slice(2)}`, [])
  return (
    <div className="space-y-2">
      <Input list={id} value={value || ''} onChange={(e) => onChange(e.target.value.trim())} placeholder={placeholder} className="font-mono" />
      <datalist id={id}>
        {events.map((e) => (
          <option key={e.name} value={e.name} />
        ))}
      </datalist>
      {allowBuiltIn && (
        <div className="flex flex-wrap gap-1.5">
          {Object.entries(BUILT_IN_EVENTS).map(([name, label]) => (
            <button
              key={name}
              type="button"
              onClick={() => onChange(name)}
              className={`h-7 rounded-md border px-2 text-xs transition-colors ${
                value === name ? 'border-accent bg-accent-soft text-accent' : 'border-border text-muted hover:text-text'
              }`}
            >
              {label}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

function DurationInput({ value, onChange, allowEmpty = false }) {
  const parsed = parseDuration(value) || (allowEmpty ? null : { amount: 1, unit: 'days' })
  const [amount, setAmount] = useState(parsed ? String(parsed.amount) : '')
  const unit = parsed?.unit || 'days'

  useEffect(() => {
    const p = parseDuration(value)
    setAmount(p ? String(p.amount) : '')
  }, [value])

  function emit(nextAmount, nextUnit) {
    if (allowEmpty && (nextAmount === '' || Number(nextAmount) === 0)) {
      onChange(null)
      return
    }
    onChange(formatDuration(nextAmount, nextUnit))
  }

  return (
    <div className="flex gap-2">
      <Input
        type="number"
        min={allowEmpty ? 0 : 1}
        value={amount}
        placeholder={allowEmpty ? 'No limit' : ''}
        onChange={(e) => {
          setAmount(e.target.value)
          emit(e.target.value, unit)
        }}
        className="w-28"
      />
      <Select value={unit} onChange={(e) => emit(amount || 1, e.target.value)} className="flex-1">
        {DURATION_UNITS.map((u) => (
          <option key={u} value={u}>
            {u}
          </option>
        ))}
      </Select>
    </div>
  )
}

// "12" -> 12, "true" -> true; anything else stays text.
function coerce(raw) {
  if (/^-?\d+(\.\d+)?$/.test(raw)) return Number(raw)
  if (raw === 'true') return true
  if (raw === 'false') return false
  return raw
}

function ValueInput({ value, onChange, suggestions, varNamespaces }) {
  const isVar = value && typeof value === 'object' && 'var' in value
  const id = useMemo(() => `vv-${Math.random().toString(36).slice(2)}`, [])
  return (
    <div className="flex gap-1.5">
      {isVar ? (
        <>
          <Input
            list={id}
            value={value.var}
            onChange={(e) => onChange({ var: e.target.value.trim() })}
            className="font-mono"
            placeholder={`${varNamespaces[0]}.field`}
          />
          <datalist id={id}>
            {suggestions.map((s) => (
              <option key={s} value={s} />
            ))}
          </datalist>
        </>
      ) : (
        <Input value={value === null || value === undefined ? '' : String(value)} onChange={(e) => onChange(coerce(e.target.value))} placeholder="Value" />
      )}
      <button
        type="button"
        title={isVar ? 'Compare to a fixed value' : 'Compare to a variable'}
        onClick={() => onChange(isVar ? '' : { var: `${varNamespaces[0]}.` })}
        className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border transition-colors ${
          isVar ? 'border-accent bg-accent-soft text-accent' : 'border-border text-muted hover:text-text'
        }`}
      >
        <Braces className="h-4 w-4" />
      </button>
    </div>
  )
}

/**
 * Rules in Resend's shape. The UI edits one level - "all/any of these" - which
 * covers what people build by hand; a deeper group created through the API
 * is shown read-only rather than flattened and lost.
 */
function RuleBuilder({ value, onChange, fields, varNamespaces, suggestions, allowEmpty = false }) {
  const nested = value && (value.type === 'and' || value.type === 'or') && value.rules?.some((r) => r.type !== 'rule')
  const match = value?.type === 'or' ? 'or' : 'and'
  const rules = !value ? [] : value.type === 'rule' ? [value] : value.rules || []
  const fieldList = useMemo(() => `rf-${Math.random().toString(36).slice(2)}`, [])

  function emit(nextRules, nextMatch = match) {
    if (nextRules.length === 0) onChange(allowEmpty ? null : { type: 'rule', field: `${fields[0]}.`, operator: 'eq', value: '' })
    else if (nextRules.length === 1) onChange(nextRules[0])
    else onChange({ type: nextMatch, rules: nextRules })
  }

  function setRule(i, patch) {
    emit(rules.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  }

  if (nested) {
    return (
      <p className="rounded-lg border border-border px-3 py-2 text-xs text-muted">
        This condition uses nested rule groups, which can only be edited through the API.
      </p>
    )
  }

  return (
    <div className="space-y-3">
      {rules.length > 1 && (
        <div className="flex items-center gap-2 text-xs text-muted">
          Match
          <Select value={match} onChange={(e) => emit(rules, e.target.value)} className="!h-8 w-24">
            <option value="and">all</option>
            <option value="or">any</option>
          </Select>
          of these rules
        </div>
      )}
      <datalist id={fieldList}>
        {suggestions.map((s) => (
          <option key={s} value={s} />
        ))}
      </datalist>
      {rules.map((rule, i) => (
        <div key={i} className="space-y-2 rounded-lg border border-border p-3">
          <div className="flex gap-1.5">
            <Input
              list={fieldList}
              value={rule.field || ''}
              onChange={(e) => setRule(i, { field: e.target.value.trim() })}
              placeholder={`${fields[0]}.field`}
              className="font-mono"
            />
            <button
              type="button"
              aria-label="Remove rule"
              onClick={() => emit(rules.filter((_, j) => j !== i))}
              className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-surface-2 hover:text-text"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
          <Select
            value={rule.operator || 'eq'}
            onChange={(e) => {
              const op = e.target.value
              const patch = { operator: op }
              if (NO_VALUE_OPS.includes(op)) patch.value = undefined
              else if (rule.value === undefined) patch.value = ''
              setRule(i, patch)
            }}
          >
            {OPERATORS.map((o) => (
              <option key={o.value} value={o.value}>
                {o.label}
              </option>
            ))}
          </Select>
          {!NO_VALUE_OPS.includes(rule.operator) && (
            <ValueInput value={rule.value} onChange={(v) => setRule(i, { value: v })} suggestions={suggestions} varNamespaces={varNamespaces} />
          )}
        </div>
      ))}
      <Button
        variant="outline"
        size="sm"
        onClick={() => emit([...rules, { type: 'rule', field: `${fields[0]}.`, operator: 'eq', value: '' }])}
      >
        <Plus className="h-4 w-4" /> {rules.length ? 'Add rule' : 'Add filter'}
      </Button>
      <p className="text-xs text-muted">
        Fields start with {fields.map((f) => <code key={f} className="mx-0.5 text-accent">{f}.</code>)}
        {fields.includes('contact') && (
          <>
            {' '}- <code className="text-accent">contact.plan</code> reads a custom property.
          </>
        )}
      </p>
    </div>
  )
}

function fieldSuggestions(ctx, namespaces) {
  const out = []
  if (namespaces.includes('event')) (ctx.triggerFields || []).forEach((k) => out.push(`event.${k}`))
  if (namespaces.includes('contact')) {
    ;['email', 'first_name', 'last_name', 'unsubscribed'].forEach((k) => out.push(`contact.${k}`))
    ;(ctx.propertyKeys || []).forEach((k) => out.push(`contact.${k}`))
  }
  if (namespaces.includes('wait_events')) {
    for (const w of ctx.waitEvents || []) {
      const schema = ctx.events.find((e) => e.name === w)?.schema || {}
      const keys = Object.keys(schema)
      if (keys.length) keys.forEach((k) => out.push(`wait_events.${w}.${k}`))
      else out.push(`wait_events.${w}.`)
    }
  }
  return out
}

// ------------------------------------------------------------------ forms

function TriggerForm({ config, onChange, ctx }) {
  return (
    <>
      <Field label="Event" hint="The automation starts each time your app sends this event for a contact.">
        <EventPicker value={config.event_name} onChange={(v) => onChange({ ...config, event_name: v })} events={ctx.events} />
      </Field>
      {config.event_name && !config.event_name.startsWith('sendscape:') && (
        <div>
          <div className="mb-1.5 text-xs font-medium text-text">Send it from your app</div>
          <pre className="overflow-x-auto rounded-lg border border-border bg-surface-2 p-3 font-mono text-[11px] leading-relaxed text-text">
            {`curl -X POST ${PUBLIC_API_URL}/v1/events/send \\
  -H "Authorization: Bearer $SENDSCAPE_API_KEY" \\
  -H "Content-Type: application/json" \\
  -d '{"event": "${config.event_name}",
       "email": "jane@example.com",
       "payload": {"plan": "pro"}}'`}
          </pre>
        </div>
      )}
    </>
  )
}

function SendEmailForm({ config, onChange, ctx }) {
  const verified = (ctx.domains || []).filter((d) => d.verification_status === 'verified' && d.sending_enabled !== false)
  const [local, domain] = (config.from || '').includes('@') ? config.from.split('@') : ['hello', verified[0]?.domain || '']
  const set = (patch) => onChange({ ...config, ...patch })
  const textareaRef = useRef(null)

  // Default the sender once domains are known.
  useEffect(() => {
    if (!config.from && verified[0]) set({ from: `hello@${verified[0].domain}` })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [verified.length])

  // The editor's onUpdate outlives this render; read the newest config.
  const configRef = useRef(config)
  configRef.current = config

  const editor = useEditor({
    extensions: [StarterKit, Link.configure({ openOnClick: false })],
    content: config.editor_mode === 'html' ? '' : config.html || '',
    editorProps: { attributes: { class: 'broadcast-editor-content' } },
    onUpdate: ({ editor: ed }) => onChange({ ...configRef.current, html: ed.getHTML() }),
  })
  function switchMode(mode) {
    if (mode === config.editor_mode) return
    if (mode === 'rich') editor?.commands.setContent(config.html || '')
    set({ editor_mode: mode, html: mode === 'rich' ? editor?.getHTML() || config.html : config.html })
  }

  function insertTag(tag) {
    if (config.editor_mode === 'rich') {
      editor?.chain().focus().insertContent(tag).run()
      return
    }
    const el = textareaRef.current
    const html = config.html || ''
    const at = el ? el.selectionStart : html.length
    set({ html: html.slice(0, at) + tag + html.slice(at) })
  }

  const tagGroups = [
    { label: 'Event', tags: (ctx.triggerFields || []).map((k) => ({ label: k, tag: `{{event.${k}}}` })) },
    ...(ctx.waitEvents || []).map((w) => ({
      label: `Waited for ${w}`,
      tags: Object.keys(ctx.events.find((e) => e.name === w)?.schema || {}).map((k) => ({ label: k, tag: `{{wait_events.${w}.${k}}}` })),
    })),
  ]

  return (
    <>
      <Field label="From">
        <div className="flex items-center gap-1.5">
          <Input value={local} onChange={(e) => set({ from: `${e.target.value.trim()}@${domain}` })} className="min-w-0 flex-1" />
          <span className="text-muted">@</span>
          <Select value={domain} onChange={(e) => set({ from: `${local}@${e.target.value}` })} className="min-w-0 flex-1">
            {!verified.some((d) => d.domain === domain) && domain && <option value={domain}>{domain}</option>}
            {verified.length === 0 && !domain && <option value="">No verified domain</option>}
            {verified.map((d) => (
              <option key={d.id} value={d.domain}>
                {d.domain}
              </option>
            ))}
          </Select>
        </div>
      </Field>
      <Field label="Sender name" hint="optional">
        <Input value={config.from_name || ''} onChange={(e) => set({ from_name: e.target.value })} placeholder="Acme" />
      </Field>
      <Field label="Reply-to" hint="optional">
        <Input type="email" value={config.reply_to || ''} onChange={(e) => set({ reply_to: e.target.value })} placeholder="support@yourdomain.com" />
      </Field>
      <Field
        label="Subject"
        hint={
          <>
            Use <code className="text-accent">{'{{event.plan}}'}</code> or{' '}
            <code className="text-accent">{'{{first_name|there}}'}</code> to personalise.
          </>
        }
      >
        <Input value={config.subject || ''} onChange={(e) => set({ subject: e.target.value })} placeholder="Welcome aboard" />
      </Field>

      <div className="overflow-hidden rounded-xl border border-border">
        <div className="flex flex-wrap items-center justify-between gap-1 border-b border-border px-2 py-1.5">
          <div className="flex gap-1">
            {['rich', 'html'].map((mode) => (
              <button
                key={mode}
                type="button"
                onClick={() => switchMode(mode)}
                className={`h-7 rounded-md px-2.5 text-xs transition-colors ${
                  config.editor_mode === mode ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2'
                }`}
              >
                {mode === 'rich' ? 'Editor' : 'HTML'}
              </button>
            ))}
          </div>
          <div className="flex items-center gap-0.5">
            {config.editor_mode === 'rich' && editor && <Toolbar editor={editor} />}
            <InsertTagMenu propertyKeys={ctx.propertyKeys || []} onInsert={insertTag} groups={tagGroups} />
          </div>
        </div>
        {config.editor_mode === 'rich' ? (
          <div className="broadcast-editor min-h-48 px-4 py-3" onClick={() => editor?.chain().focus().run()}>
            <EditorContent editor={editor} />
          </div>
        ) : (
          <textarea
            ref={textareaRef}
            value={config.html || ''}
            onChange={(e) => set({ html: e.target.value })}
            spellCheck={false}
            className="h-64 w-full resize-y bg-bg p-3 font-mono text-xs text-text focus:outline-none"
            placeholder="<p>Your email HTML…</p>"
          />
        )}
      </div>
      <p className="text-xs text-muted">
        An unsubscribe link is added automatically. Unsubscribed and suppressed contacts skip this step; the rest of the
        automation still runs.
      </p>
    </>
  )
}

function DelayForm({ config, onChange }) {
  return (
    <Field label="Wait for" hint="Between 1 minute and 30 days.">
      <DurationInput value={config.duration} onChange={(v) => onChange({ ...config, duration: v })} />
    </Field>
  )
}

function WaitForm({ config, onChange, ctx }) {
  return (
    <>
      <Field label="Event to wait for">
        <EventPicker value={config.event_name} onChange={(v) => onChange({ ...config, event_name: v })} events={ctx.events} placeholder="order.paid" />
      </Field>
      <Field label="Time out after" hint="Leave empty to wait as long as 30 days. The Timed out branch runs if it never arrives.">
        <DurationInput value={config.timeout} allowEmpty onChange={(v) => onChange({ ...config, timeout: v })} />
      </Field>
      <Field label="Only continue for events where…" hint="Optional. Compare the incoming event to the one that started this run, e.g. the same order id.">
        <RuleBuilder
          value={config.filter_rule}
          onChange={(v) => onChange({ ...config, filter_rule: v })}
          fields={['event', 'contact']}
          varNamespaces={['event', 'contact']}
          suggestions={fieldSuggestions(ctx, ['event', 'contact'])}
          allowEmpty
        />
      </Field>
    </>
  )
}

function ConditionForm({ config, onChange, ctx }) {
  const ns = ['event', 'contact', 'wait_events']
  return (
    <Field label="Continue down Yes when…">
      <RuleBuilder value={config} onChange={onChange} fields={ns} varNamespaces={ns} suggestions={fieldSuggestions(ctx, ns)} />
    </Field>
  )
}

function VarOrText({ value, onChange, placeholder }) {
  return (
    <ValueInput
      value={value ?? ''}
      onChange={(v) => onChange(typeof v === 'number' || typeof v === 'boolean' ? String(v) : v)}
      suggestions={[]}
      varNamespaces={['event', 'contact']}
      placeholder={placeholder}
    />
  )
}

function ContactUpdateForm({ config, onChange }) {
  const props = Object.entries(config.properties || {})
  const set = (patch) => onChange({ ...config, ...patch })

  function setProp(i, key, value) {
    const next = props.map(([k, v], j) => (j === i ? [key, value] : [k, v]))
    set({ properties: Object.fromEntries(next) })
  }

  return (
    <>
      {['first_name', 'last_name'].map((f) => (
        <div key={f}>
          <Checkbox
            label={f === 'first_name' ? 'Set first name' : 'Set last name'}
            checked={config[f] !== undefined}
            onChange={(e) => {
              const next = { ...config }
              if (e.target.checked) next[f] = { var: `event.${f}` }
              else delete next[f]
              onChange(next)
            }}
          />
          {config[f] !== undefined && (
            <div className="mt-2">
              <VarOrText value={config[f]} onChange={(v) => set({ [f]: v })} />
            </div>
          )}
        </div>
      ))}

      <div>
        <div className="mb-2 text-sm font-medium text-text">Properties</div>
        <div className="space-y-2">
          {props.map(([k, v], i) => (
            <div key={i} className="space-y-1.5 rounded-lg border border-border p-2.5">
              <div className="flex gap-1.5">
                <Input
                  value={k}
                  onChange={(e) => setProp(i, e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_').slice(0, 40), v)}
                  placeholder="property_name"
                  className="font-mono"
                />
                <button
                  type="button"
                  aria-label="Remove property"
                  onClick={() => set({ properties: Object.fromEntries(props.filter((_, j) => j !== i)) })}
                  className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-surface-2 hover:text-text"
                >
                  <X className="h-4 w-4" />
                </button>
              </div>
              <VarOrText value={v} onChange={(nv) => setProp(i, k, nv)} />
            </div>
          ))}
          <Button
            variant="outline"
            size="sm"
            onClick={() => set({ properties: { ...(config.properties || {}), [`property_${props.length + 1}`]: '' } })}
          >
            <Plus className="h-4 w-4" /> Add property
          </Button>
        </div>
      </div>

      <Checkbox
        label="Unsubscribe the contact from marketing email"
        checked={config.unsubscribed === true}
        onChange={(e) => {
          const next = { ...config }
          if (e.target.checked) next.unsubscribed = true
          else delete next.unsubscribed
          onChange(next)
        }}
      />
      <p className="text-xs text-muted">
        An automation can unsubscribe someone, never re-subscribe them - that is the contact&apos;s own choice.
      </p>
    </>
  )
}

function GroupForm({ config, onChange, ctx }) {
  return (
    <Field label="Contact group">
      <Select value={config.group_id ?? ''} onChange={(e) => onChange({ group_id: e.target.value ? Number(e.target.value) : null })}>
        <option value="">Choose a group…</option>
        {(ctx.groups || []).map((g) => (
          <option key={g.id} value={g.id}>
            {g.name}
          </option>
        ))}
      </Select>
    </Field>
  )
}

function DeleteForm() {
  return (
    <p className="rounded-lg bg-warning-soft px-3 py-2 text-xs text-warning">
      Deletes the contact from your audience and ends the automation for them. If they had unsubscribed, that is
      remembered should they be added again.
    </p>
  )
}

function WebhookForm({ config, onChange }) {
  const headers = Object.entries(config.headers || {})
  const set = (patch) => onChange({ ...config, ...patch })
  const setHeaders = (list) => set({ headers: list.length ? Object.fromEntries(list) : null })

  return (
    <>
      <Field label="URL" hint="We POST the contact, the trigger event and any waited-for events as JSON. Must be public https.">
        <Input value={config.url || ''} onChange={(e) => set({ url: e.target.value.trim() })} placeholder="https://example.com/hooks/sendscape" />
      </Field>
      <Field label="Signing secret" hint="optional - signs the request with the Sendscape-Signature header, like our webhooks.">
        <Input value={config.secret || ''} onChange={(e) => set({ secret: e.target.value })} className="font-mono" />
      </Field>
      <div>
        <div className="mb-2 text-sm font-medium text-text">Headers</div>
        <div className="space-y-2">
          {headers.map(([k, v], i) => (
            <div key={i} className="flex gap-1.5">
              <Input value={k} onChange={(e) => setHeaders(headers.map((h, j) => (j === i ? [e.target.value, h[1]] : h)))} placeholder="X-Header" className="font-mono" />
              <Input value={v} onChange={(e) => setHeaders(headers.map((h, j) => (j === i ? [h[0], e.target.value] : h)))} placeholder="value" />
              <button
                type="button"
                aria-label="Remove header"
                onClick={() => setHeaders(headers.filter((_, j) => j !== i))}
                className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-surface-2 hover:text-text"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
          ))}
          <Button variant="outline" size="sm" onClick={() => setHeaders([...headers, [`X-Header-${headers.length + 1}`, '']])}>
            <Plus className="h-4 w-4" /> Add header
          </Button>
        </div>
      </div>
      <p className="text-xs text-muted">A response outside 2xx fails the run, so later steps do not run.</p>
    </>
  )
}

const FORMS = {
  trigger: TriggerForm,
  send_email: SendEmailForm,
  delay: DelayForm,
  wait_for_event: WaitForm,
  condition: ConditionForm,
  contact_update: ContactUpdateForm,
  add_to_group: GroupForm,
  remove_from_group: GroupForm,
  contact_delete: DeleteForm,
  webhook: WebhookForm,
}
