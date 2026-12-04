// Quota usage bar. Turns amber as the user approaches their cap, red at the
// limit - quiet by default, loud only near danger.
export default function QuotaBar({ used, limit, label }) {
  const pct = limit > 0 ? Math.min(100, Math.round((used / limit) * 100)) : 0
  const tone = pct >= 100 ? 'danger' : pct >= 80 ? 'warning' : 'accent'
  const barColor = { accent: 'bg-accent', warning: 'bg-warning', danger: 'bg-danger' }[tone]

  return (
    <div>
      <div className="mb-1.5 flex items-baseline justify-between">
        <span className="text-sm text-muted">{label}</span>
        <span className="font-mono text-sm text-text">
          {used.toLocaleString()} <span className="text-muted">/ {limit.toLocaleString()}</span>
        </span>
      </div>
      <div className="h-2 w-full overflow-hidden rounded-full bg-surface-2">
        <div
          className={`h-full rounded-full ${barColor} transition-[width,background-color] duration-500`}
          style={{ width: `${pct}%` }}
        />
      </div>
    </div>
  )
}
