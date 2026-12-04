import { useEffect, useLayoutEffect, useState } from 'react'
import { Calendar, ChevronDown, ChevronLeft, ChevronRight } from 'lucide-react'
import useDismiss from '../lib/useDismiss'
import { formatDate } from '../lib/dates'

// Local-time YYYY-MM-DD. Never toISOString() - that is UTC and would shift the
// day for anyone east of Greenwich, which is most of our customers.
export function dayKey(d) {
  const m = `${d.getMonth() + 1}`.padStart(2, '0')
  const day = `${d.getDate()}`.padStart(2, '0')
  return `${d.getFullYear()}-${m}-${day}`
}

function daysAgo(n) {
  const d = new Date()
  d.setDate(d.getDate() - n)
  return d
}

// from/to are inclusive day keys; null/null means no date filter at all.
export const PRESETS = [
  { key: 'all', label: 'All time', range: () => ({ from: null, to: null }) },
  { key: 'today', label: 'Today', range: () => ({ from: dayKey(new Date()), to: dayKey(new Date()) }) },
  { key: 'yesterday', label: 'Yesterday', range: () => ({ from: dayKey(daysAgo(1)), to: dayKey(daysAgo(1)) }) },
  { key: 'last3', label: 'Last 3 days', range: () => ({ from: dayKey(daysAgo(2)), to: dayKey(new Date()) }) },
  { key: 'last7', label: 'Last 7 days', range: () => ({ from: dayKey(daysAgo(6)), to: dayKey(new Date()) }) },
  { key: 'last15', label: 'Last 15 days', range: () => ({ from: dayKey(daysAgo(14)), to: dayKey(new Date()) }) },
  { key: 'last30', label: 'Last 30 days', range: () => ({ from: dayKey(daysAgo(29)), to: dayKey(new Date()) }) },
]

export const ALL_TIME = { preset: 'all', from: null, to: null }

const WEEKDAYS = ['S', 'M', 'T', 'W', 'T', 'F', 'S']
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']

function labelFor(value) {
  if (value.preset !== 'custom') {
    return PRESETS.find((p) => p.key === value.preset)?.label || 'All time'
  }
  return value.from === value.to ? formatDate(value.from) : `${formatDate(value.from)} - ${formatDate(value.to)}`
}

/**
 * Presets plus a month grid for a custom range. value is
 * { preset, from, to } where from/to are YYYY-MM-DD or null.
 */
export default function DateRangePicker({ value, onChange }) {
  const [open, setOpen] = useState(false)
  const ref = useDismiss(open, () => setOpen(false))
  const [pendingStart, setPendingStart] = useState(null)
  const [cursor, setCursor] = useState(() => {
    const base = value.to ? new Date(`${value.to}T00:00:00`) : new Date()
    return { year: base.getFullYear(), month: base.getMonth() }
  })

  const today = dayKey(new Date())
  const now = new Date()
  const atCurrentMonth = cursor.year === now.getFullYear() && cursor.month === now.getMonth()

  // The panel is ~480px wide, so on phones it cannot hang off the trigger
  // without running past a viewport edge whatever it anchors to. Below sm it
  // pins to the viewport gutters instead, just under the trigger.
  const [fixedTop, setFixedTop] = useState(null)

  useLayoutEffect(() => {
    if (!open || window.matchMedia('(min-width: 640px)').matches) {
      setFixedTop(null)
      return
    }
    const rect = ref.current?.getBoundingClientRect()
    if (rect) setFixedTop(Math.round(rect.bottom + 4))
  }, [open, ref])

  // A viewport-pinned panel would drift away from its trigger on resize.
  useEffect(() => {
    if (!open) return
    const close = () => setOpen(false)
    window.addEventListener('resize', close)
    return () => window.removeEventListener('resize', close)
  }, [open])

  const pinned = fixedTop != null
  const panelClass = pinned
    ? 'fixed inset-x-4 z-30 flex flex-col rounded-lg border border-border bg-surface p-2 shadow-xl'
    : 'absolute right-0 z-20 mt-1 flex w-[min(30rem,calc(100vw-2rem))] flex-col rounded-lg border border-border bg-surface p-2 shadow-xl sm:flex-row'

  function pickPreset(p) {
    setPendingStart(null)
    onChange({ preset: p.key, ...p.range() })
    setOpen(false)
  }

  // First click arms a start, second closes the range (swapping if reversed).
  function pickDay(key) {
    if (!pendingStart) {
      setPendingStart(key)
      return
    }
    const [from, to] = pendingStart <= key ? [pendingStart, key] : [key, pendingStart]
    setPendingStart(null)
    onChange({ preset: 'custom', from, to })
    setOpen(false)
  }

  function shiftMonth(delta) {
    setCursor((c) => {
      const d = new Date(c.year, c.month + delta, 1)
      return { year: d.getFullYear(), month: d.getMonth() }
    })
  }

  const first = new Date(cursor.year, cursor.month, 1)
  const blanks = first.getDay()
  const daysInMonth = new Date(cursor.year, cursor.month + 1, 0).getDate()
  const rangeStart = pendingStart || value.from
  const rangeEnd = pendingStart ? pendingStart : value.to

  return (
    <div ref={ref} className="relative shrink-0">
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="dialog"
        aria-expanded={open}
        className="flex h-8 items-center gap-2 rounded-lg border border-border bg-surface px-3 text-sm text-text transition-colors hover:border-accent/40"
      >
        <Calendar className="h-4 w-4 shrink-0 text-accent" />
        <span className="whitespace-nowrap">{labelFor(value)}</span>
        <ChevronDown className={`h-4 w-4 shrink-0 text-muted transition-transform ${open ? 'rotate-180' : ''}`} />
      </button>

      {open && (
        <div className={panelClass} style={pinned ? { top: fixedTop } : undefined}>
          <div className="flex flex-wrap gap-1 border-border pb-2 sm:w-40 sm:shrink-0 sm:flex-col sm:flex-nowrap sm:border-r sm:pb-0 sm:pr-2">
            {PRESETS.map((p) => (
              <button
                key={p.key}
                onClick={() => pickPreset(p)}
                className={`rounded-lg px-2.5 py-1.5 text-left text-sm transition-colors hover:bg-surface-2 sm:w-full ${
                  value.preset === p.key ? 'bg-surface-2 text-accent' : 'text-text'
                }`}
              >
                {p.label}
              </button>
            ))}
          </div>

          <div className="min-w-0 flex-1 pt-2 sm:pl-3 sm:pt-0">
            <div className="mb-2 flex items-center justify-between">
              <button
                onClick={() => shiftMonth(-1)}
                aria-label="Previous month"
                className="rounded-lg p-1 text-muted transition-colors hover:bg-surface-2 hover:text-text"
              >
                <ChevronLeft className="h-4 w-4" />
              </button>
              <span className="text-sm text-text">
                {MONTHS[cursor.month]} {cursor.year}
              </span>
              <button
                onClick={() => shiftMonth(1)}
                disabled={atCurrentMonth}
                aria-label="Next month"
                className="rounded-lg p-1 text-muted transition-colors hover:bg-surface-2 hover:text-text disabled:opacity-30 disabled:hover:bg-transparent"
              >
                <ChevronRight className="h-4 w-4" />
              </button>
            </div>

            <div className="grid grid-cols-7 gap-0.5 text-center">
              {WEEKDAYS.map((w, i) => (
                <div key={i} className="py-1 text-xs text-muted">
                  {w}
                </div>
              ))}
              {Array.from({ length: blanks }, (_, i) => (
                <div key={`b${i}`} />
              ))}
              {Array.from({ length: daysInMonth }, (_, i) => {
                const day = i + 1
                const key = dayKey(new Date(cursor.year, cursor.month, day))
                const future = key > today
                const isEdge = key === rangeStart || key === rangeEnd
                const inRange = rangeStart && rangeEnd && key > rangeStart && key < rangeEnd
                return (
                  <button
                    key={key}
                    disabled={future}
                    onClick={() => pickDay(key)}
                    className={`rounded-lg py-1.5 text-sm transition-colors disabled:cursor-not-allowed disabled:text-muted/40 ${
                      isEdge
                        ? 'bg-accent text-accent-fg'
                        : inRange
                          ? 'bg-accent-soft text-accent'
                          : `text-text hover:bg-surface-2 ${key === today ? 'ring-1 ring-inset ring-accent/40' : ''}`
                    }`}
                  >
                    {day}
                  </button>
                )
              })}
            </div>
            <p className="mt-2 text-xs text-muted">
              {pendingStart ? 'Pick the end date' : 'Pick a start and end date for a custom range'}
            </p>
          </div>
        </div>
      )}
    </div>
  )
}
