import { PALETTE_GROUPS, STEP_TYPES } from '../../lib/automation'
import { STEP_MIME } from './Canvas'

// The step list beside the canvas. Drag a step onto empty canvas to place
// it unconnected, onto a wire or an "Add step" slot to splice it in; a click
// adds it in the middle of the view.
export default function StepPalette({ onPick, disabled = false }) {
  return (
    <div className="space-y-4">
      <p className="text-xs text-muted">Drag a step onto the canvas, or onto a connection to insert it.</p>
      {PALETTE_GROUPS.map((group) => (
        <div key={group}>
          <div className="mb-1.5 text-[11px] font-medium uppercase tracking-wide text-muted">{group}</div>
          <div className="space-y-1.5">
            {Object.entries(STEP_TYPES)
              .filter(([, d]) => d.group === group)
              .map(([type, d]) => (
                <button
                  key={type}
                  type="button"
                  disabled={disabled}
                  draggable={!disabled}
                  onDragStart={(e) => {
                    e.dataTransfer.setData(STEP_MIME, type)
                    e.dataTransfer.effectAllowed = 'move'
                  }}
                  onClick={() => onPick(type)}
                  title={d.description}
                  className="flex w-full cursor-grab items-center gap-2.5 rounded-lg border border-border bg-surface px-2.5 py-2 text-left transition-colors hover:border-accent/60 hover:bg-surface-2 active:cursor-grabbing disabled:cursor-not-allowed disabled:opacity-50"
                >
                  <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-accent-soft text-accent">
                    <d.icon className="h-3.5 w-3.5" />
                  </span>
                  <span className="min-w-0 truncate text-sm text-text">{d.label}</span>
                </button>
              ))}
          </div>
        </div>
      ))}
    </div>
  )
}
