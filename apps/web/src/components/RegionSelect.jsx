import { useState } from 'react'
import { Check, ChevronDown } from 'lucide-react'
import useDismiss from '../lib/useDismiss'

// Hand-drawn 4:3 flags for the sending regions. Inline SVG, not emoji:
// Windows renders regional-indicator emoji as two plain letters.
const FLAGS = {
  SG: (
    <>
      <rect width="20" height="7.5" fill="#EF3340" />
      <rect y="7.5" width="20" height="7.5" fill="#fff" />
      <circle cx="5" cy="3.75" r="2.6" fill="#fff" />
      <circle cx="6.1" cy="3.75" r="2.4" fill="#EF3340" />
    </>
  ),
  MY: (
    <>
      <rect width="20" height="15" fill="#fff" />
      {[0, 2, 4, 6, 8, 10, 12].map((i) => (
        <rect key={i} y={i * 1.071} width="20" height="1.071" fill="#CC0001" />
      ))}
      <rect width="10" height="8.57" fill="#010066" />
      <circle cx="4.1" cy="4.29" r="2.9" fill="#FC0" />
      <circle cx="4.9" cy="4.29" r="2.4" fill="#010066" />
      <path d="M7.6 2.5 8 3.75 9.3 3.75 8.25 4.5 8.65 5.75 7.6 5 6.55 5.75 6.95 4.5 5.9 3.75 7.2 3.75Z" fill="#FC0" />
    </>
  ),
  JP: (
    <>
      <rect width="20" height="15" fill="#fff" />
      <circle cx="10" cy="7.5" r="4.2" fill="#BC002D" />
    </>
  ),
  US: (
    <>
      <rect width="20" height="15" fill="#fff" />
      {[0, 2, 4, 6, 8, 10, 12].map((i) => (
        <rect key={i} y={i * 1.154} width="20" height="1.154" fill="#B22234" />
      ))}
      <rect width="9" height="8.08" fill="#3C3B6E" />
    </>
  ),
  IE: (
    <>
      <rect width="6.67" height="15" fill="#169B62" />
      <rect x="6.67" width="6.67" height="15" fill="#fff" />
      <rect x="13.33" width="6.67" height="15" fill="#FF883E" />
    </>
  ),
  BR: (
    <>
      <rect width="20" height="15" fill="#009C3B" />
      <path d="M10 1.8 18 7.5 10 13.2 2 7.5Z" fill="#FFDF00" />
      <circle cx="10" cy="7.5" r="3.3" fill="#002776" />
    </>
  ),
}

export function Flag({ code, className = '' }) {
  const body = FLAGS[code]
  if (!body) return <span className={`inline-block h-3.5 w-5 rounded-sm bg-surface-2 ${className}`} />
  return (
    <svg
      viewBox="0 0 20 15"
      aria-hidden="true"
      className={`h-3.5 w-5 shrink-0 overflow-hidden rounded-[3px] ring-1 ring-border ${className}`}
    >
      {body}
    </svg>
  )
}

// regions: [{ id, label, flag, enabled }] from GET /domains/regions.
export default function RegionSelect({ regions, value, onChange, disabled }) {
  const [open, setOpen] = useState(false)
  const ref = useDismiss(open, () => setOpen(false))
  const current = regions.find((r) => r.id === value)

  return (
    <div ref={ref} className="relative">
      <button
        type="button"
        disabled={disabled}
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="listbox"
        aria-expanded={open}
        className="flex h-10 w-full items-center justify-between gap-2 rounded-lg border border-border bg-bg px-3 text-sm text-text transition-colors hover:border-accent/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/40 disabled:cursor-not-allowed disabled:opacity-60"
      >
        <span className="flex min-w-0 items-center gap-2.5">
          {current && <Flag code={current.flag} />}
          <span className="truncate">{current ? current.label : 'Choose a region'}</span>
        </span>
        <ChevronDown className={`h-4 w-4 shrink-0 text-muted transition-transform ${open ? 'rotate-180' : ''}`} />
      </button>
      {open && (
        <div
          role="listbox"
          className="absolute left-0 right-0 z-20 mt-1 max-h-64 overflow-y-auto rounded-lg border border-border bg-surface p-1 shadow-xl"
        >
          {regions.map((r) => (
            <button
              key={r.id}
              type="button"
              role="option"
              aria-selected={r.id === value}
              aria-disabled={!r.enabled}
              disabled={!r.enabled}
              onClick={() => {
                onChange(r.id)
                setOpen(false)
              }}
              className={`flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2 text-left text-sm transition-colors ${
                r.enabled ? 'hover:bg-surface-2' : 'cursor-not-allowed opacity-50'
              } ${r.id === value ? 'text-accent' : 'text-text'}`}
            >
              <span className="flex min-w-0 items-center gap-2.5">
                <Flag code={r.flag} />
                <span className="truncate">{r.label}</span>
              </span>
              <span className="flex shrink-0 items-center gap-2 text-xs text-muted">
                {!r.enabled && 'Coming soon'}
                {r.id === value && <Check className="h-3.5 w-3.5 text-accent" />}
              </span>
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
