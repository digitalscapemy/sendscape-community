import { useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { CornerDownLeft, FileText, Search, X } from 'lucide-react'
import { DOCS, TABS, placement } from './meta'
import { useDocHref } from './ui'

// ⌘K search over every docs page's title, summary and description. The index
// is the registry itself (a few dozen pages), so it needs no build step and no
// third-party service, and works the same in the prerendered HTML.

const tabLabel = Object.fromEntries(TABS.map((t) => [t.id, t.label]))

const INDEX = DOCS.map((d) => {
  const where = placement(d.id)
  return {
    ...d,
    where: [tabLabel[where.tab], where.group].filter((x, i, a) => x && a.indexOf(x) === i).join(' / '),
    hay: `${d.nav} ${d.h1} ${d.summary} ${d.description} ${d.endpoint ? `${d.endpoint.method} ${d.endpoint.path}` : ''}`.toLowerCase(),
  }
})

function score(entry, words) {
  let s = 0
  for (const w of words) {
    if (!entry.hay.includes(w)) return 0
    if (entry.nav.toLowerCase().includes(w)) s += 3
    if (entry.h1.toLowerCase().includes(w)) s += 2
    s += 1
  }
  return s
}

export function SearchButton({ onOpen, className = '' }) {
  return (
    <button
      type="button"
      onClick={onOpen}
      className={`flex h-9 items-center gap-2 rounded-lg border border-border-glass bg-surface/50 px-3 text-sm text-muted transition-colors hover:border-accent/40 hover:text-text ${className}`}
    >
      <Search className="h-4 w-4 shrink-0" aria-hidden="true" />
      <span className="flex-1 text-left">Search docs...</span>
      <kbd className="hidden rounded border border-border-glass px-1.5 font-mono text-[10px] sm:inline">⌘K</kbd>
    </button>
  )
}

export default function DocsSearch({ open, onClose }) {
  const navigate = useNavigate()
  const href = useDocHref()
  const [q, setQ] = useState('')
  const [cursor, setCursor] = useState(0)
  const inputRef = useRef(null)

  useEffect(() => {
    if (!open) return
    setQ('')
    setCursor(0)
    // After the dialog paints.
    const t = setTimeout(() => inputRef.current?.focus(), 0)
    return () => clearTimeout(t)
  }, [open])

  const results = useMemo(() => {
    const words = q.toLowerCase().split(/\s+/).filter(Boolean)
    if (!words.length) return INDEX.filter((d) => ['introduction', 'quickstart', 'api-send-email', 'verify-domain', 'webhooks', 'smtp'].includes(d.id))
    return INDEX.map((d) => [score(d, words), d])
      .filter(([s]) => s > 0)
      .sort((a, b) => b[0] - a[0])
      .slice(0, 12)
      .map(([, d]) => d)
  }, [q])

  if (!open) return null

  function go(entry) {
    onClose()
    navigate(href(entry.id))
  }

  function onKeyDown(e) {
    if (e.key === 'ArrowDown') {
      e.preventDefault()
      setCursor((c) => Math.min(c + 1, results.length - 1))
    } else if (e.key === 'ArrowUp') {
      e.preventDefault()
      setCursor((c) => Math.max(c - 1, 0))
    } else if (e.key === 'Enter' && results[cursor]) {
      go(results[cursor])
    } else if (e.key === 'Escape') {
      onClose()
    }
  }

  return (
    <div className="fixed inset-0 z-[60] flex items-start justify-center bg-black/60 px-4 pt-[12vh] backdrop-blur-sm" onMouseDown={onClose}>
      <div
        role="dialog"
        aria-label="Search documentation"
        className="w-full max-w-xl overflow-hidden rounded-2xl border border-border-glass bg-surface shadow-2xl"
        onMouseDown={(e) => e.stopPropagation()}
      >
        <div className="flex items-center gap-3 border-b border-border-glass px-4">
          <Search className="h-4 w-4 shrink-0 text-muted" aria-hidden="true" />
          <input
            ref={inputRef}
            value={q}
            onChange={(e) => {
              setQ(e.target.value)
              setCursor(0)
            }}
            onKeyDown={onKeyDown}
            placeholder="Search the docs"
            aria-label="Search the docs"
            className="h-12 min-w-0 flex-1 bg-transparent text-sm text-text placeholder:text-muted focus:outline-none"
          />
          <button type="button" onClick={onClose} aria-label="Close search" className="rounded-md p-1 text-muted hover:text-text">
            <X className="h-4 w-4" />
          </button>
        </div>

        <ul className="max-h-[55vh] overflow-y-auto p-2">
          {!q && <li className="px-3 pt-1 pb-2 text-xs font-medium text-muted">Popular</li>}
          {results.map((r, i) => (
            <li key={r.id}>
              <button
                type="button"
                onMouseEnter={() => setCursor(i)}
                onClick={() => go(r)}
                className={`flex w-full items-start gap-3 rounded-lg px-3 py-2.5 text-left ${i === cursor ? 'bg-accent/10' : ''}`}
              >
                <FileText className={`mt-0.5 h-4 w-4 shrink-0 ${i === cursor ? 'text-accent' : 'text-muted'}`} aria-hidden="true" />
                <span className="min-w-0 flex-1">
                  <span className="block text-xs text-muted">{r.where}</span>
                  <span className="block truncate text-sm font-medium text-text">{r.h1}</span>
                  <span className="block truncate text-xs text-muted">{r.summary}</span>
                </span>
                {i === cursor && <CornerDownLeft className="mt-1 h-3.5 w-3.5 shrink-0 text-muted" aria-hidden="true" />}
              </button>
            </li>
          ))}
          {q && !results.length && <li className="px-3 py-8 text-center text-sm text-muted">No results for &ldquo;{q}&rdquo;</li>}
        </ul>
      </div>
    </div>
  )
}
