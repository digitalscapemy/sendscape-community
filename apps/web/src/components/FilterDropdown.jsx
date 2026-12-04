import { useState } from 'react'
import { Check, ChevronDown } from 'lucide-react'
import useDismiss from '../lib/useDismiss'

// A filter pill: 32px trigger + a menu of options, one of which is active.
// Options are { value, label }; value null is the "all" option.
// side="top" opens the menu upward, for triggers near the bottom of the screen.
export default function FilterDropdown({ options, value, onChange, label, align = 'right', side = 'bottom' }) {
  const [open, setOpen] = useState(false)
  const ref = useDismiss(open, () => setOpen(false))
  const active = options.find((o) => o.value === value)

  return (
    <div ref={ref} className="relative shrink-0">
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-label={label}
        className="flex h-8 max-w-[12rem] items-center gap-2 rounded-lg border border-border bg-surface px-3 text-sm text-text transition-colors hover:border-accent/40"
      >
        <span className="truncate">{active?.label || options[0]?.label}</span>
        <ChevronDown className={`h-4 w-4 shrink-0 text-muted transition-transform ${open ? 'rotate-180' : ''}`} />
      </button>
      {open && (
        <div
          role="menu"
          // Right-aligned from sm up; on mobile the trigger sits near the left
          // edge, so anchoring right would push the panel off-screen.
          className={`absolute ${align === 'right' ? 'left-0 sm:left-auto sm:right-0' : 'left-0'} z-20 ${side === 'top' ? 'bottom-full mb-1' : 'mt-1'} max-h-72 min-w-[13rem] overflow-y-auto rounded-lg border border-border bg-surface p-1 shadow-xl`}
        >
          {options.map((o) => (
            <button
              key={o.value ?? 'all'}
              role="menuitem"
              onClick={() => {
                onChange(o.value)
                setOpen(false)
              }}
              className={`flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2 text-left text-sm transition-colors hover:bg-surface-2 ${
                o.value === value ? 'text-accent' : 'text-text'
              }`}
            >
              <span className="truncate">{o.label}</span>
              {o.value === value && <Check className="h-3.5 w-3.5 shrink-0" />}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
