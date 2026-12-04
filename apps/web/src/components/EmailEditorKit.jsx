import { useState } from 'react'
import { Bold, Braces, Heading2, Italic, Link2, Link2Off, List, ListOrdered } from 'lucide-react'
import useDismiss from '../lib/useDismiss'

// Rich-editor pieces shared by the broadcast composer and the automation
// Send email step, so both write email the same way.
//
// `groups` adds extra sections to the tag menu: [{label, tags: [{label, tag}]}]
// (the automation editor uses it for {{event.*}} variables).

// Built-in fields first, then every custom property the account's contacts
// carry. The first-name entry ships with a fallback so a blank name never
// renders as "Hi ," - the most common merge-tag mistake.
const BUILT_IN_TAGS = [
  { label: 'First name', tag: '{{first_name|there}}' },
  { label: 'Last name', tag: '{{last_name}}' },
  { label: 'Email address', tag: '{{email}}' },
  { label: 'Unsubscribe link', tag: '{{unsubscribe_url}}' },
]

export function InsertTagMenu({ propertyKeys, onInsert, groups = [] }) {
  const [open, setOpen] = useState(false)
  const ref = useDismiss(open, () => setOpen(false))

  return (
    <div ref={ref} className="relative">
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="menu"
        aria-expanded={open}
        title="Insert a merge tag"
        className={`flex h-8 items-center gap-1.5 rounded-md px-2 text-xs transition-colors ${
          open ? 'bg-accent-soft text-accent' : 'text-muted hover:bg-surface hover:text-text'
        }`}
      >
        <Braces className="h-4 w-4" />
        <span className="hidden sm:inline">Insert tag</span>
      </button>
      {open && (
        <div
          role="menu"
          className="absolute right-0 z-20 mt-1 w-60 max-h-72 overflow-y-auto rounded-lg border border-border bg-surface p-1 shadow-xl"
        >
          <div className="px-2 pb-1 pt-1.5 text-[11px] uppercase tracking-wide text-muted">Contact fields</div>
          {BUILT_IN_TAGS.map((t) => (
            <TagOption key={t.tag} {...t} onPick={() => { onInsert(t.tag); setOpen(false) }} />
          ))}
          {propertyKeys.length > 0 && (
            <>
              <div className="mt-1 border-t border-border px-2 pb-1 pt-2 text-[11px] uppercase tracking-wide text-muted">
                Properties
              </div>
              {propertyKeys.map((key) => (
                <TagOption key={key} label={key} tag={`{{${key}}}`} onPick={() => { onInsert(`{{${key}}}`); setOpen(false) }} />
              ))}
            </>
          )}
          {groups.map((g) =>
            g.tags.length ? (
              <div key={g.label}>
                <div className="mt-1 border-t border-border px-2 pb-1 pt-2 text-[11px] uppercase tracking-wide text-muted">
                  {g.label}
                </div>
                {g.tags.map((t) => (
                  <TagOption key={t.tag} {...t} onPick={() => { onInsert(t.tag); setOpen(false) }} />
                ))}
              </div>
            ) : null,
          )}
          <p className="border-t border-border px-2 pb-1 pt-2 text-[11px] text-muted">
            Add a fallback after a pipe: <span className="font-mono">{'{{city|your city}}'}</span>
          </p>
        </div>
      )}
    </div>
  )
}

function TagOption({ label, tag, onPick }) {
  return (
    <button
      type="button"
      role="menuitem"
      onClick={onPick}
      className="flex w-full items-center justify-between gap-3 rounded-lg px-2 py-1.5 text-left text-sm text-text transition-colors hover:bg-surface-2"
    >
      <span className="truncate">{label}</span>
      <span className="shrink-0 font-mono text-[11px] text-muted">{tag}</span>
    </button>
  )
}

export function Toolbar({ editor }) {
  function setLink() {
    const prev = editor.getAttributes('link').href
    const url = window.prompt('Link URL', prev || 'https://')
    if (url === null) return
    if (url === '') {
      editor.chain().focus().unsetLink().run()
      return
    }
    editor.chain().focus().setLink({ href: url }).run()
  }

  const buttons = [
    { icon: Bold, action: () => editor.chain().focus().toggleBold().run(), active: () => editor.isActive('bold'), label: 'Bold' },
    { icon: Italic, action: () => editor.chain().focus().toggleItalic().run(), active: () => editor.isActive('italic'), label: 'Italic' },
    { icon: Heading2, action: () => editor.chain().focus().toggleHeading({ level: 2 }).run(), active: () => editor.isActive('heading', { level: 2 }), label: 'Heading' },
    { icon: List, action: () => editor.chain().focus().toggleBulletList().run(), active: () => editor.isActive('bulletList'), label: 'Bullet list' },
    { icon: ListOrdered, action: () => editor.chain().focus().toggleOrderedList().run(), active: () => editor.isActive('orderedList'), label: 'Numbered list' },
    { icon: Link2, action: setLink, active: () => editor.isActive('link'), label: 'Link' },
    { icon: Link2Off, action: () => editor.chain().focus().unsetLink().run(), active: () => false, label: 'Remove link' },
  ]

  return (
    <div className="flex items-center gap-0.5">
      {buttons.map((b) => (
        <button
          key={b.label}
          onClick={b.action}
          aria-label={b.label}
          title={b.label}
          className={`rounded-md p-1.5 transition-colors ${
            b.active() ? 'bg-accent-soft text-accent' : 'text-muted hover:bg-surface hover:text-text'
          }`}
        >
          <b.icon className="h-4 w-4" />
        </button>
      ))}
    </div>
  )
}

