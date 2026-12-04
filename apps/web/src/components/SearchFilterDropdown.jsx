import { useEffect, useRef, useState } from 'react'
import { Check, ChevronDown, Search, X } from 'lucide-react'
import useDismiss from '../lib/useDismiss'
import { Spinner } from './ui'

// FilterDropdown's look, for lists too long to render whole (every user, every
// domain on the platform): the menu has a search box and asks `load(search)`
// for at most a page of { value, label, sub? } options. `valueLabel` is the
// selected option's label, kept by the parent because the current page of
// results may not contain it. onChange(null) clears back to `allLabel`.
export default function SearchFilterDropdown({ value, valueLabel, onChange, load, allLabel, placeholder = 'Search…', label }) {
  const [open, setOpen] = useState(false)
  const [search, setSearch] = useState('')
  const [options, setOptions] = useState(null)
  const ref = useDismiss(open, () => setOpen(false))
  const inputRef = useRef(null)

  useEffect(() => {
    if (!open) return
    let alive = true
    const t = setTimeout(
      () => load(search.trim()).then((o) => alive && setOptions(o)).catch(() => alive && setOptions([])),
      search ? 250 : 0,
    )
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [open, search, load])

  useEffect(() => {
    if (open) inputRef.current?.focus()
    else {
      setSearch('')
      setOptions(null)
    }
  }, [open])

  function pick(option) {
    onChange(option)
    setOpen(false)
  }

  return (
    <div ref={ref} className="relative shrink-0">
      <div className="flex h-8 max-w-[14rem] items-center rounded-lg border border-border bg-surface text-sm text-text transition-colors hover:border-accent/40">
        <button
          type="button"
          onClick={() => setOpen((v) => !v)}
          aria-haspopup="menu"
          aria-expanded={open}
          aria-label={label}
          className="flex h-full min-w-0 flex-1 items-center gap-2 pl-3 pr-2"
        >
          <span className={`truncate ${value ? 'text-text' : ''}`}>{value ? valueLabel : allLabel}</span>
          {!value && (
            <ChevronDown className={`h-4 w-4 shrink-0 text-muted transition-transform ${open ? 'rotate-180' : ''}`} />
          )}
        </button>
        {value && (
          <button
            type="button"
            onClick={() => onChange(null)}
            aria-label={`Clear ${label}`}
            className="mr-1.5 flex h-5 w-5 shrink-0 items-center justify-center rounded text-muted hover:bg-surface-2 hover:text-text"
          >
            <X className="h-3.5 w-3.5" />
          </button>
        )}
      </div>
      {open && (
        <div
          role="menu"
          className="absolute left-0 z-20 mt-1 w-72 overflow-hidden rounded-lg border border-border bg-surface shadow-xl sm:left-auto sm:right-0"
        >
          <div className="relative border-b border-border p-1.5">
            <Search className="pointer-events-none absolute left-3.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted" />
            <input
              ref={inputRef}
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={placeholder}
              className="h-8 w-full rounded-md bg-bg pl-7 pr-2 text-sm text-text placeholder:text-muted focus:outline-none"
            />
          </div>
          <div className="max-h-72 overflow-y-auto p-1">
            <MenuItem active={!value} onClick={() => pick(null)} label={allLabel} />
            {options === null ? (
              <div className="flex justify-center py-4">
                <Spinner className="h-4 w-4" />
              </div>
            ) : options.length === 0 ? (
              <p className="px-3 py-3 text-xs text-muted">No matches.</p>
            ) : (
              options.map((o) => (
                <MenuItem key={o.value} active={o.value === value} onClick={() => pick(o)} label={o.label} sub={o.sub} />
              ))
            )}
          </div>
        </div>
      )}
    </div>
  )
}

function MenuItem({ active, onClick, label, sub }) {
  return (
    <button
      role="menuitem"
      onClick={onClick}
      className={`flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2 text-left text-sm transition-colors hover:bg-surface-2 ${
        active ? 'text-accent' : 'text-text'
      }`}
    >
      <span className="min-w-0">
        <span className="block truncate">{label}</span>
        {sub && <span className="block truncate text-xs text-muted">{sub}</span>}
      </span>
      {active && <Check className="h-3.5 w-3.5 shrink-0" />}
    </button>
  )
}
