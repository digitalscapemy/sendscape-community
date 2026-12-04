import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { Calendar, ChevronDown } from 'lucide-react'
import { formatDate } from '../lib/dates'
import { RANGES, rangeOf } from '../lib/overviewStats'

// Shared by the customer Overview and the superadmin Email metrics page:
// the range menu and the reputation gauge.

// Mockup-style date-range picker: calendar icon + "Jul 18 - Jul 24, 2026" +
// chevron, opening a menu of the ranges. Dates come from the loaded stats
// (server truth) and fall back to a local computation while loading. All time
// starts at the first send, which only the server knows.
function spanFor(key, days) {
  if (days?.length) {
    return `${formatDate(new Date(`${days[0]}T00:00:00`))} - ${formatDate(new Date(`${days[days.length - 1]}T00:00:00`))}`
  }
  const { start, label } = rangeOf(key)
  return start ? `${formatDate(start())} - ${formatDate(new Date())}` : label
}

export function RangeDropdown({ range, onChange, days }) {
  const [open, setOpen] = useState(false)
  const ref = useRef(null)

  // The menu is ~280px wide and `right-0` anchors it to the trigger's right
  // edge; where the trigger sits near the left of a narrow viewport that pushes
  // the panel off the left edge. Below sm it pins to the viewport gutters just
  // under the trigger instead, so it can never hang off either edge.
  const [fixedTop, setFixedTop] = useState(null)

  useLayoutEffect(() => {
    if (!open || window.matchMedia('(min-width: 640px)').matches) {
      setFixedTop(null)
      return
    }
    const rect = ref.current?.getBoundingClientRect()
    if (rect) setFixedTop(Math.round(rect.bottom + 4))
  }, [open])

  useEffect(() => {
    if (!open) return
    function onDocClick(e) {
      if (ref.current && !ref.current.contains(e.target)) setOpen(false)
    }
    function onKey(e) {
      if (e.key === 'Escape') setOpen(false)
    }
    // A viewport-pinned panel would drift away from its trigger on resize.
    const close = () => setOpen(false)
    document.addEventListener('mousedown', onDocClick)
    document.addEventListener('keydown', onKey)
    window.addEventListener('resize', close)
    return () => {
      document.removeEventListener('mousedown', onDocClick)
      document.removeEventListener('keydown', onKey)
      window.removeEventListener('resize', close)
    }
  }, [open])

  const pinned = fixedTop != null
  const panelClass = pinned
    ? 'fixed inset-x-4 z-30 overflow-hidden rounded-lg border border-border bg-surface shadow-xl'
    : 'absolute right-0 z-20 mt-1 min-w-[280px] overflow-hidden rounded-lg border border-border bg-surface shadow-xl'

  return (
    <div ref={ref} className="relative shrink-0">
      <button
        onClick={() => setOpen((v) => !v)}
        className="flex items-center gap-2 rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text transition-colors hover:border-accent/40"
      >
        <Calendar className="h-4 w-4 text-accent" />
        {spanFor(range, days)}
        <ChevronDown className={`h-4 w-4 text-muted transition-transform ${open ? 'rotate-180' : ''}`} />
      </button>
      {open && (
        <div className={panelClass} style={pinned ? { top: fixedTop } : undefined}>
          {RANGES.map((r) => (
            <button
              key={r.key}
              onClick={() => {
                onChange(r.key)
                setOpen(false)
              }}
              className={`flex w-full items-center justify-between gap-4 px-3 py-2 text-left text-sm transition-colors hover:bg-surface-2 ${
                r.key === range ? 'text-accent' : 'text-text'
              }`}
            >
              <span className="whitespace-nowrap">{r.label}</span>
              <span className="whitespace-nowrap text-xs text-muted">
                {r.key === range ? spanFor(r.key, days) : r.start ? spanFor(r.key) : ''}
              </span>
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

// A linear gauge with the AWS danger threshold marked at 50% of the track.
export function Gauge({ label, value, limit }) {
  const pct = Math.min(100, (value / (limit * 2)) * 100)
  const over = value > limit
  return (
    <div>
      <div className="mb-1 flex items-baseline justify-between">
        <span className="text-xs text-muted">{label}</span>
        <span className={`font-mono text-xs ${over ? 'text-danger' : 'text-text'}`}>
          {(value * 100).toFixed(2)}%
        </span>
      </div>
      <div className="relative h-2 w-full overflow-hidden rounded-full bg-surface-2">
        <div
          className={`h-full rounded-full ${over ? 'bg-danger' : 'bg-success'} transition-[width,background-color] duration-500`}
          style={{ width: `${pct}%` }}
        />
        <div className="absolute inset-y-0 left-1/2 w-px bg-danger/60" title={`Limit ${limit * 100}%`} />
      </div>
    </div>
  )
}
